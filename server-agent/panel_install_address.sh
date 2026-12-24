# Shared address validation for the fresh bootstrap and panel installer.

validate_panel_address() {
    panel_host=$panel_domain
    if [[ -n $panel_ip ]]; then
        [[ -z $panel_domain ]] || fail 'Choose either --panel-domain or --panel-ip.'
        [[ $panel_ip =~ ^(0|[1-9][0-9]{0,2})(\.(0|[1-9][0-9]{0,2})){3}$ ]] ||
            fail 'Provide a valid IPv4 address with --panel-ip.'
        local octet
        local -a octets
        IFS=. read -r -a octets <<< "$panel_ip"
        for octet in "${octets[@]}"; do
            ((octet <= 255)) || fail 'Provide a valid IPv4 address with --panel-ip.'
        done
        [[ $panel_ip != 0.0.0.0 ]] || fail 'Use the IPv4 address reachable by your browser.'
        panel_host=$panel_ip
    elif [[ -n $panel_domain ]]; then
        [[ ${#panel_domain} -le 253 && $panel_domain =~ ^([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z][a-z0-9-]{1,62}$ ]] ||
            fail 'Provide a valid hostname with --panel-domain.'
    fi
}
