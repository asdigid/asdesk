"""Strict DNS RDATA validation and canonical-zone transformations; no shell execution."""
import hashlib
import ipaddress
import re

TYPES={'A','AAAA','CNAME','MX','TXT','CAA','SRV'}
TOKEN=re.compile(r'"(?:[^"\\\r\n]|\\(?:[0-9]{3}|[^\r\n]))*"|[^\s"()]+')

def tokens(text):
    if not isinstance(text,str) or len(text)>8192 or any(ord(c)<32 and c not in '\t ' for c in text):
        raise ValueError('Invalid DNS value.')
    result=[];position=0
    for match in TOKEN.finditer(text):
        if text[position:match.start()].strip():raise ValueError('Invalid DNS quoting.')
        result.append(match.group());position=match.end()
    if text[position:].strip():raise ValueError('Invalid DNS quoting.')
    return result

def name(value,zone,wildcard=False):
    if not isinstance(value,str) or len(value)>254:raise ValueError('Invalid record name.')
    value=value.strip().lower()
    if value=='@':value=zone+'.'
    elif not value.endswith('.'):value=value+'.'+zone+'.'
    bare=value[:-1]
    if len(bare)>253:raise ValueError('Record name is too long.')
    labels=bare.split('.')
    for i,label in enumerate(labels):
        if wildcard and i==0 and label=='*':continue
        if not re.fullmatch(r'[a-z0-9_](?:[a-z0-9_-]{0,61}[a-z0-9_])?',label):raise ValueError('Invalid record name.')
    return value

def target(value,zone):
    result=name(value,zone)
    if '_' in result:raise ValueError('Target must be a hostname.')
    return result

def number(value,maximum=65535):
    if not isinstance(value,str) or not value.isascii() or not value.isdigit() or int(value)>maximum:raise ValueError('Invalid numeric DNS value.')
    return str(int(value))

def quoted(value):
    if not value.startswith('"') or not value.endswith('"'):raise ValueError('Use double quotes around text values.')
    inside=value[1:-1];i=0;length=0
    while i<len(inside):
        if inside[i]=='\\':
            i+=1
            if i>=len(inside):raise ValueError('Invalid text escape.')
            if inside[i:i+3].isdigit():
                if int(inside[i:i+3])>255:raise ValueError('Invalid text byte.')
                i+=3
            else:i+=1
            length+=1
        else:length+=len(inside[i].encode());i+=1
    if length>255:raise ValueError('Each quoted TXT chunk must be at most 255 bytes.')
    return value

def txt_value(value):
    """Quote literal input and split DNS TXT strings without changing their bytes."""
    if not isinstance(value,str) or not value or len(value)>8192 or any(ord(c)<32 and c!='\t' or ord(c)==127 for c in value):
        raise ValueError('Invalid DNS TXT value.')
    if value.lstrip().startswith('"'):
        strings=tokens(value)
        if not strings or any(not part.startswith('"') or not part.endswith('"') for part in strings):
            raise ValueError('TXT value must be plain text or complete double-quoted strings.')
    else:
        literal=''
        for byte in value.encode('utf-8'):
            literal+=('\\'+chr(byte)) if byte in (34,92) else chr(byte) if 32<=byte<127 else '\\'+format(byte,'03d')
        strings=['"'+literal+'"']
    result=[]
    for string in strings:
        inside=string[1:-1];index=0;chunk='';size=0
        while index<len(inside):
            start=index
            if inside[index]=='\\':
                index+=1
                if index>=len(inside):raise ValueError('Invalid text escape.')
                digits=inside[index:index+3]
                if len(digits)==3 and digits.isascii() and digits.isdigit():
                    if int(digits)>255:raise ValueError('Invalid text byte.')
                    index+=3;width=1
                else:
                    width=len(inside[index].encode('utf-8'));index+=1
            else:
                width=len(inside[index].encode('utf-8'));index+=1
            if size+width>255:
                result.append('"'+chunk+'"');chunk='';size=0
            chunk+=inside[start:index];size+=width
        result.append('"'+chunk+'"')
    normalized=' '.join(result)
    if len(normalized)>8192:raise ValueError('Invalid DNS TXT value: encoded text exceeds the 8192-character limit.')
    return normalized

def record(data,zone):
    if not isinstance(data,dict) or set(data)!={'name','type','ttl','value'}:raise ValueError('Unexpected DNS record fields.')
    kind=data['type']
    if kind not in TYPES:raise ValueError('This record type is read-only.')
    ttl=data['ttl']
    if type(ttl)is not int or not 60<=ttl<=604800:raise ValueError('TTL must be between 60 and 604800 seconds.')
    owner_input = data['name']
    if isinstance(owner_input, str):
        plain = owner_input.strip().lower()
        if plain == zone or plain.endswith('.' + zone):
            owner_input = plain + '.'
    owner = name(owner_input, zone, True)
    if owner!=zone+'.' and not owner.endswith('.'+zone+'.'):raise ValueError('Record is outside the zone.')
    t=[] if kind=='TXT' else tokens(data['value']);rdata=None
    if kind in ('A','AAAA') and len(t)==1:
        expected = 4 if kind == 'A' else 6
        try:
            ip = ipaddress.ip_address(t[0])
        except ValueError:
            raise ValueError(f'Enter a valid IPv{expected} address.') from None
        if ip.version != expected or '%' in t[0]:
            raise ValueError(f'Enter a valid IPv{expected} address.')
        rdata=str(ip)
    elif kind=='CNAME' and len(t)==1:rdata=target(t[0],zone)
    elif kind=='MX' and len(t)==2:rdata=number(t[0])+' '+('.' if t[1]=='.' else target(t[1],zone))
    elif kind=='SRV' and len(t)==4:rdata=' '.join([number(v) for v in t[:3]]+['.' if t[3]=='.' else target(t[3],zone)])
    elif kind=='TXT':rdata=txt_value(data['value'])
    elif kind=='CAA' and len(t)==3:
        if not re.fullmatch(r'[a-zA-Z0-9]{1,15}',t[1]):raise ValueError('Invalid CAA tag.')
        rdata=number(t[0],255)+' '+t[1].lower()+' '+quoted(t[2])
    if rdata is None:raise ValueError('Invalid value for '+kind+'.')
    return {'name':owner,'type':kind,'ttl':ttl,'value':rdata}

def canonical_records(text):
    # named-checkzone -D -s full gives absolute owner names and explicit TTLs.
    chunks=[];current='';depth=0;quoted_string=False;escape=False;comment=False
    for c in text:
        if comment:
            if c!='\n':continue
            comment=False
        if escape:current+=c;escape=False;continue
        if c=='\\':current+=c;escape=True;continue
        if c=='"':quoted_string=not quoted_string;current+=c;continue
        if not quoted_string:
            if c==';':comment=True;continue
            if c=='(':depth+=1;current+=' ';continue
            if c==')':depth-=1;current+=' ';continue
            if depth<0:raise ValueError('Malformed canonical zone.')
            if c=='\n' and depth==0:
                if current.strip():chunks.append(current.strip())
                current='';continue
        current+=' ' if c=='\n' else c
    if current.strip():chunks.append(current.strip())
    if depth or quoted_string or escape:raise ValueError('Malformed canonical zone.')
    rows=[]
    for line in chunks:
        match=re.fullmatch(r'(\S+)\s+(\d+)\s+IN\s+([A-Z0-9]+)\s+(.+)',line)
        if not match:raise ValueError('Unsupported canonical zone format.')
        owner,ttl,kind,value=match.groups();value=' '.join(tokens(value))
        row={'name':owner.lower(),'ttl':int(ttl),'type':kind,'value':value}
        row['id']=identity(row);rows.append(row)
    if len(rows)>5000:raise ValueError('Zone exceeds the record-management limit.')
    return rows

def identity(row):
    return hashlib.sha256((row['name']+'\t'+str(row['ttl'])+'\t'+row['type']+'\t'+row['value']).encode()).hexdigest()

def protected(rows,zone,hostnames):
    names={x.rstrip('.').lower()+'.' for x in hostnames}
    names.update(row['value'].lower() for row in rows if row['type']=='NS')
    return names

def editable(row,zone,protected_names):
    return row['type'] in TYPES and row['name'] not in protected_names

def editable_zone_rows(text):
    rows = canonical_records(text)
    if any(row['type'] in ('DNSKEY','RRSIG','NSEC','NSEC3','NSEC3PARAM','CDS','CDNSKEY') for row in rows):
        raise ValueError('Signed zones require DNSSEC-aware administration.')
    return rows


def transform_rows(rows,zone,action,old_id,new_data,protected_names):
    if action not in ('add','edit','delete'):raise ValueError('Unknown record action.')
    old=next((r for r in rows if r['id']==old_id),None)
    if action!='add' and (not old or not editable(old,zone,protected_names)):raise ValueError('Record changed or is protected.')
    if action=='add' and old_id is not None:raise ValueError('Unexpected previous record.')
    if action=='delete' and new_data is not None:raise ValueError('Unexpected deletion data.')
    candidate=record(new_data,zone) if action!='delete' else None
    if candidate and not editable(candidate,zone,protected_names):raise ValueError('Infrastructure record is protected.')
    changed_owner=old['name'] if old else candidate['name']
    for r in rows:
        if r['type'] in ('NS','DNAME') and r['name']!=zone+'.' and (changed_owner==r['name'] or changed_owner.endswith('.'+r['name'])):raise ValueError('Delegated names require administrator review.')
    result = rows if action == 'add' else [row for row in rows if row['id'] != old_id]
    if candidate:
        for r in result:
            if r['name']==candidate['name'] and (r['type']=='CNAME' or candidate['type']=='CNAME'):raise ValueError('CNAME cannot coexist with other records at this name.')
        if candidate['type']=='CNAME' and candidate['name']==zone+'.':raise ValueError('The zone apex cannot be a CNAME.')
        candidate['id'] = identity(candidate)
        if any(row['id'] == candidate['id'] for row in result):raise ValueError('Duplicate record.')
        if any(r['type'] in ('NS','DNAME') and r['name']!=zone+'.' and (candidate['name']==r['name'] or candidate['name'].endswith('.'+r['name'])) for r in result):raise ValueError('Record is below a delegation.')
        result.append(candidate)
    if len(result) > 5000:
        raise ValueError('Zone exceeds the record-management limit.')
    return result


def render_change(result):
    soa=[r for r in result if r['type']=='SOA']
    if len(soa)!=1:raise ValueError('Exactly one SOA record is required.')
    parts=tokens(soa[0]['value'])
    if len(parts)!=7:raise ValueError('Unexpected SOA data.')
    parts[2]=str((int(parts[2])+1)%2**32);soa[0]['value']=' '.join(parts)
    output=''.join(f"{r['name']}\t{r['ttl']}\tIN\t{r['type']}\t{r['value']}\n" for r in result)
    return output


def transform(text, zone, action, old_id, new_data, protected_names):
    rows = editable_zone_rows(text)
    return render_change(transform_rows(rows, zone, action, old_id, new_data, protected_names))


def single_serial(text, original):
    rows = canonical_records(text)
    before = next(row for row in canonical_records(original) if row['type'] == 'SOA')
    serial = (int(tokens(before['value'])[2]) + 1) % (2**32)
    for row in rows:
        if row['type'] == 'SOA':
            parts = tokens(row['value'])
            parts[2] = str(serial)
            row['value'] = ' '.join(parts)
    return ''.join(f"{row['name']}\t{row['ttl']}\tIN\t{row['type']}\t{row['value']}\n" for row in rows)


def add_lines(text, zone, source, protected_names):
    if not isinstance(source, str) or len(source.encode()) > 65536:
        raise ValueError('Multiline records must be at most 64 KB.')
    lines = [line.strip() for line in source.splitlines() if line.strip() and not line.lstrip().startswith(('#', ';'))]
    if not 1 <= len(lines) <= 50:
        raise ValueError('Enter between 1 and 50 DNS records.')
    rows = editable_zone_rows(text)
    for index, line in enumerate(lines, 1):
        fields = line.split(None, 3)
        if len(fields) != 4:
            raise ValueError('Line '+str(index)+': use NAME TTL TYPE VALUE.')
        try:
            data = {'name': fields[0], 'ttl': int(fields[1]), 'type': fields[2].upper(), 'value': fields[3]}
            transform_rows(rows, zone, 'add', None, data, protected_names)
        except ValueError as error:
            raise ValueError('Line '+str(index)+': '+str(error))
    return render_change(rows)


def delete_many(text, zone, ids, protected_names):
    if not isinstance(ids, list) or not 1 <= len(ids) <= 50 or any(not isinstance(key, str) or not re.fullmatch('[a-f0-9]{64}', key) for key in ids) or len(set(ids)) != len(ids):
        raise ValueError('Select between 1 and 50 distinct DNS records.')
    rows = {row['id']: row for row in canonical_records(text)}
    if any(key not in rows or not editable(rows[key], zone, protected_names) for key in ids):
        raise ValueError('Record changed or is protected.')
    changed = text
    for key in ids:
        changed = transform(changed, zone, 'delete', key, None, protected_names)
    return single_serial(changed, text)


def replace_text(text, zone, source, protected_names):
    """Canonical record text only: no BIND directives or external file reads."""
    if not isinstance(source, str) or len(source.encode()) > 524288:
        raise ValueError('Zone text must be at most 512 KB.')
    proposed = canonical_records(source)
    previous = canonical_records(text)
    if any(not row['name'].endswith('.') for row in proposed):
        raise ValueError('Text mode requires absolute names ending with a dot.')
    if len({row['id'] for row in proposed}) != len(proposed):
        raise ValueError('Duplicate record.')
    editable_only = source.partition('\n')[0].rstrip('\r') == '; ASDIG EDITABLE RECORDS ONLY'
    if editable_only:
        if any(not editable(row, zone, protected_names) for row in proposed):
            raise ValueError('SOA, NS and infrastructure records are managed separately. Remove protected entries from this editor.')
        proposed.extend(row for row in previous if not editable(row, zone, protected_names))
    protected_before = sorted(row['id'] for row in previous if not editable(row, zone, protected_names))
    protected_after = sorted(row['id'] for row in proposed if not editable(row, zone, protected_names))
    if protected_before != protected_after:
        raise ValueError('SOA, NS and infrastructure records must remain unchanged in text mode. The SOA serial is updated automatically.')
    old_ids = {row['id'] for row in previous}
    new_ids = {row['id'] for row in proposed}
    changed = text
    for row in previous:
        if row['id'] not in new_ids:
            changed = transform(changed, zone, 'delete', row['id'], None, protected_names)
    for row in proposed:
        if row['id'] not in old_ids:
            changed = transform(changed, zone, 'add', None, {key: row[key] for key in ('name', 'type', 'ttl', 'value')}, protected_names)
    if old_ids == new_ids:
        raise ValueError('No DNS changes were entered.')
    return single_serial(changed, text)
