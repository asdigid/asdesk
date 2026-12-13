"""Restricted MariaDB resource names and database-level grants."""
import re
PROTECTED={'mysql','information_schema','performance_schema','sys','asdig_panel', 'asdesk_panel'}
ROLES={'read_only':'SELECT, SHOW VIEW','read_write':'SELECT, INSERT, UPDATE, DELETE, SHOW VIEW','full':'ALL PRIVILEGES'}
def account_name(value):
    if not isinstance(value,str) or not re.fullmatch(r'[a-z][a-z0-9_]{2,15}',value) or value in {'root','asdesk','mysql','nginx','apache','named'}:raise ValueError('Invalid account identity.')
    return value

def resource(owner,suffix,user=False):
    account_name(owner)
    if not isinstance(suffix,str) or not re.fullmatch(r'[a-z][a-z0-9_]{0,31}',suffix):raise ValueError('Use a lowercase suffix starting with a letter.')
    name=owner+'_'+suffix
    if len(name)>(32 if user else 64) or name in PROTECTED:raise ValueError('Resource name is too long or protected.')
    return name

def identifier(value):
    if not isinstance(value,str) or not re.fullmatch(r'[a-z][a-z0-9_]{2,63}',value) or value in PROTECTED:raise ValueError('Protected or invalid database.')
    return '`'+value+'`'

def grant_identifier(value):
    identifier(value)
    # MariaDB database grants treat _ as a wildcard, even inside backticks.
    return '`'+value.replace('_','\\_')+'`'

def user_literal(value):
    if not isinstance(value,str) or not re.fullmatch(r'[a-z][a-z0-9_]{2,31}',value) or value in {'root','asdig','asdesk','mysql'}:raise ValueError('Protected or invalid SQL user.')
    return "'"+value+"'@'localhost'"

def password_hash(value):
    if not isinstance(value,str) or not re.fullmatch(r'\*[A-F0-9]{40}',value):raise ValueError('Invalid native password hash.')
    return value

def grant_sql(database,user,role):
    if role not in ROLES:raise ValueError('Unknown database access profile.')
    return 'GRANT '+ROLES[role]+' ON '+grant_identifier(database)+'.* TO '+user_literal(user)

def database_pattern(pattern,name):
    """MariaDB mysql.db patterns: escaped underscores are literal; % and _ can be wildcards."""
    expression='';escaped=False
    for char in pattern:
        if escaped:expression+=re.escape(char);escaped=False
        elif char=='\\':escaped=True
        elif char=='%':expression+='.*'
        elif char=='_':expression+='.'
        else:expression+=re.escape(char)
    if escaped:return False
    return re.fullmatch(expression,name) is not None
