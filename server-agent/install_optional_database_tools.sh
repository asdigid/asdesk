# Sourced by the fresh panel installer.

check_optional_database_tools() {
    if ((with_pgadmin)); then
        [[ $pgadmin_email =~ ^[A-Za-z0-9._+-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,63}$ ]] ||
            fail 'Provide an administrator email with --pgadmin-email.'
    else
        [[ -z $pgadmin_email ]] || fail '--pgadmin-email requires --with-pgadmin.'
    fi
    if ((with_mongonaut)); then
        [[ -n $mongonaut_uri_file && -f $mongonaut_uri_file && ! -L $mongonaut_uri_file && -r $mongonaut_uri_file ]] ||
            fail 'Provide the MongoDB URI in a private file with --mongonaut-uri-file.'
        local -a lines
        mapfile -t lines < "$mongonaut_uri_file"
        [[ ${#lines[@]} == 1 && ${lines[0]} =~ ^mongodb(\+srv)?://[^[:space:][:cntrl:]]+$ ]] ||
            fail 'The MongoDB URI file must contain one valid connection URI.'
        if ((apply)); then
            local mode
            mode=$(stat -c %a -- "$mongonaut_uri_file")
            [[ $(stat -c %u -- "$mongonaut_uri_file") == 0 ]] &&
                (( (8#$mode & 077) == 0 )) || fail 'The MongoDB URI file must be private and root-owned.'
        fi
    else
        [[ -z $mongonaut_uri_file ]] || fail '--mongonaut-uri-file requires --with-mongonaut.'
    fi
}

install_optional_database_tools() {
    local config_dir=/etc/asdesk/database-tools
    local units=/etc/systemd/system
    local pg_image=docker.io/dpage/pgadmin4:9.20
    local mongo_image=ghcr.io/withzu/mongonaut:1.3.1
    local -a selected=()
    local tool path port status attempt
    if ((with_pgadmin)); then selected+=(pgadmin); fi
    if ((with_mongonaut)); then selected+=(mongonaut); fi
    for tool in "${selected[@]}"; do
        for path in "$units/asdesk-$tool.service" "$config_dir/$tool.env"; do
            [[ ! -e $path && ! -L $path ]] || fail "Optional tool target already exists: $path"
        done
    done
    if ((with_pgadmin)); then
        [[ ! -e "$config_dir/pgadmin-password" && ! -L "$config_dir/pgadmin-password" ]] ||
            fail 'pgAdmin credential file already exists.'
    fi
    [[ ! -L /etc/asdesk && ! -L "$config_dir" ]] || fail 'Optional tool configuration path contains a symlink.'

    dnf -y install podman
    for tool in "${selected[@]}"; do
        if /usr/bin/podman container exists "asdesk-$tool"; then
            fail "Container already exists: asdesk-$tool"
        fi
    done
    if ((with_pgadmin)); then /usr/bin/podman pull "$pg_image"; fi
    if ((with_mongonaut)); then /usr/bin/podman pull "$mongo_image"; fi
    install -d -o root -g root -m 0700 "$config_dir"

    if ((with_pgadmin)); then
        (umask 077; set -C; openssl rand -hex 32 > "$config_dir/pgadmin-password")
        /usr/bin/podman secret create asdesk-pgadmin-initial-password "$config_dir/pgadmin-password"
        (umask 077; set -C; printf 'PGADMIN_DEFAULT_EMAIL=%s\nPGADMIN_DEFAULT_PASSWORD_FILE=/run/secrets/asdesk-pgadmin-initial-password\nPGADMIN_LISTEN_PORT=8080\nPGADMIN_LISTEN_ADDRESS=0.0.0.0\nPGADMIN_DISABLE_POSTFIX=1\n' \
            "$pgadmin_email" > "$config_dir/pgadmin.env")
        (set -C; cat > "$units/asdesk-pgadmin.service" <<UNIT
[Unit]
Description=ASDesk optional pgAdmin
Wants=network-online.target
After=network-online.target

[Service]
Restart=on-failure
RestartSec=5
ExecStart=/usr/bin/podman run --rm --pull=never --name asdesk-pgadmin --security-opt=no-new-privileges --user 5050:5050 --publish 127.0.0.1:15050:8080 --env-file $config_dir/pgadmin.env --secret asdesk-pgadmin-initial-password,uid=5050,gid=5050,mode=0400 --volume asdesk-pgadmin-data:/var/lib/pgadmin:U $pg_image
ExecStop=/usr/bin/podman stop --ignore --time 10 asdesk-pgadmin

[Install]
WantedBy=multi-user.target
UNIT
        )
    fi

    if ((with_mongonaut)); then
        local mongo_uri auth_secret
        mongo_uri=$(<"$mongonaut_uri_file")
        auth_secret=$(openssl rand -hex 32)
        (umask 077; set -C; printf 'MONGO_CONNECTION_URL=%s\nMONGONAUT_AUTH_MODE=ACCOUNT\nMONGONAUT_AUTH_SECRET=%s\n' \
            "$mongo_uri" "$auth_secret" > "$config_dir/mongonaut.env")
        (set -C; cat > "$units/asdesk-mongonaut.service" <<UNIT
[Unit]
Description=ASDesk optional Mongonaut
Wants=network-online.target
After=network-online.target

[Service]
Restart=on-failure
RestartSec=5
ExecStart=/usr/bin/podman run --rm --pull=never --name asdesk-mongonaut --security-opt=no-new-privileges --publish 127.0.0.1:18081:8081 --env-file $config_dir/mongonaut.env $mongo_image
ExecStop=/usr/bin/podman stop --ignore --time 10 asdesk-mongonaut

[Install]
WantedBy=multi-user.target
UNIT
        )
    fi
    systemctl daemon-reload
    for tool in "${selected[@]}"; do
        systemctl enable --now "asdesk-$tool.service"
        port=15050
        if [[ $tool == mongonaut ]]; then port=18081; fi
        for ((attempt=0; attempt<30; attempt++)); do
            if status=$(curl --noproxy '*' --silent --max-time 2 --output /dev/null \
                --write-out '%{http_code}' "http://127.0.0.1:$port/") && [[ $status == [23][0-9][0-9] ]]; then
                break
            fi
            sleep 2
        done
        ((attempt < 30)) || fail "$tool did not pass its local HTTP check. Review asdesk-$tool.service."
    done
    if ((with_pgadmin)); then
        printf 'Use an SSH tunnel to access pgAdmin on port 15050. The initial password is stored in %s.\n' \
            "$config_dir/pgadmin-password"
    fi
    if ((with_mongonaut)); then
        printf 'Use an SSH tunnel to access Mongonaut on port 18081 and create the initial administrator.\n'
    fi
}
