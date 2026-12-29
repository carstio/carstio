#!/usr/bin/env bash
# Create or remove Carstio's dedicated WireGuard tunnel on the host.
set -Eeuo pipefail

PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin
export PATH

PORT=${CARSTIO_WG_PORT:-51820}
PC=${CARSTIO_VPN_PC:-10.13.13.1}
TEL=${CARSTIO_VPN_PHONE:-10.13.13.2}
VPN_PORT=${CARSTIO_VPN_PORT:-8767}
BACKEND_PORT=${CARSTIO_BACKEND_PORT:-8080}
IFACE=wg-carstio
STATE=/etc/carstio-vpn
CONF=/etc/wireguard/$IFACE.conf
UNIT=/etc/systemd/system/carstio-vpn.service
FIREWALL_UNIT=/etc/systemd/system/carstio-vpn-firewall.service
OVERRIDE_DIR=/etc/systemd/system/wg-quick@$IFACE.service.d
OVERRIDE=$OVERRIDE_DIR/carstio.conf
SCRIPT_DIR=$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)
SCRIPT_PATH=$(readlink -f "${BASH_SOURCE[0]}")
ENV_HELPER=$SCRIPT_DIR/carstio_vpn_env.py
FIREWALL_HELPER=$SCRIPT_DIR/carstio_vpn_firewall.py
DAEMON_HELPER=$SCRIPT_DIR/carstio_vpn_helper.py
ENV_FILE=${CARSTIO_VPN_ENV_FILE:-/opt/carstio/.env.local}
ENDPOINT=
QR_FILE=
ACTION=install
NON_INTERACTIVE=0

usage() {
    cat <<EOF
Usage:
  sudo $0 [--endpoint HOST] [--qr-file FILE] [--env-local FILE] [--non-interactive]
  sudo $0 --rekey --endpoint HOST --qr-file FILE --env-local FILE --non-interactive
  sudo $0 --retirer [--env-local FILE]

The setup creates a dedicated tunnel, firewall service and relay. The router's
UDP $PORT forwarding must be configured separately and is never removed here.
EOF
}

while [[ $# -gt 0 ]]; do
    case "$1" in
        --endpoint) ENDPOINT=${2:?Missing endpoint}; shift 2 ;;
        --qr-file) QR_FILE=${2:?Missing QR file}; shift 2 ;;
        --env-local) ENV_FILE=${2:?Missing env file}; shift 2 ;;
        --non-interactive) NON_INTERACTIVE=1; shift ;;
        --rekey) ACTION=rekey; shift ;;
        --rollback) ACTION=rollback; shift ;;
        --retirer) ACTION=remove; shift ;;
        --retirer-parefeu) ACTION=firewall-remove; shift ;;
        -h|--help) usage; exit 0 ;;
        *) usage >&2; exit 2 ;;
    esac
done

[[ $EUID -eq 0 ]] || { echo "Run this script with sudo." >&2; exit 1; }

TEMP_DIR=$(mktemp -d /tmp/carstio-vpn.XXXXXXXXXX)
trap 'rm -rf "$TEMP_DIR"' EXIT

owner_ok() {
    [[ -f $STATE/owner ]] && [[ $(<"$STATE/owner") == "$IFACE" ]]
}

rekey_state_ok() (
    local entry
    shopt -s nullglob dotglob
    [[ -d $STATE && ! -L $STATE ]] || return 1
    for entry in "$STATE"/*; do
        case "$entry" in
            "$STATE/owner"|"$STATE/env-added"|"$STATE/firewall.nft") ;;
            *) return 1 ;;
        esac
    done
    [[ ! -L $OVERRIDE_DIR ]] || return 1
    if [[ -d $OVERRIDE_DIR ]]; then
        for entry in "$OVERRIDE_DIR"/*; do
            [[ $entry == "$OVERRIDE" ]] || return 1
        done
    fi
)

require_owner() {
    if [[ -L $STATE ]] || ! owner_ok; then
        echo "No Carstio ownership marker in $STATE; refusing to remove unknown files or rules." >&2
        exit 1
    fi
}

env_file_ok() {
    [[ $ENV_FILE == /* && -f $ENV_FILE && ! -L $ENV_FILE ]] || return 1
    [[ $(readlink -f "$ENV_FILE") == "$ENV_FILE" ]]
}

require_root_file() {
    local path=$1 owner mode
    [[ -f $path && ! -L $path ]] || { echo "Refusing non-regular helper: $path" >&2; exit 1; }
    owner=$(stat -c '%u' "$path")
    mode=$(stat -c '%a' "$path")
    if [[ $owner -ne 0 ]] || (( (8#$mode & 8#022) != 0 )); then
        echo "Helper must be root-owned and not group/world-writable: $path" >&2
        exit 1
    fi
}

require_helper_files() {
    local helper
    for helper in "$@"; do
        require_root_file "$helper"
    done
}

require_tools() {
    local tool
    for tool in wg qrencode socat nft systemctl ip curl python3 flock; do
        command -v "$tool" >/dev/null || { echo "Missing required command: $tool" >&2; exit 1; }
    done
    require_helper_files "$ENV_HELPER" "$FIREWALL_HELPER" "$DAEMON_HELPER"
}

require_remove_tools() {
    local tool
    for tool in nft systemctl python3; do
        command -v "$tool" >/dev/null || { echo "Missing required command: $tool" >&2; exit 1; }
    done
    require_helper_files "$ENV_HELPER" "$FIREWALL_HELPER"
}

stop_unit() {
    local unit=$1 state
    state=$(systemctl show --property=LoadState --value "$unit")
    if [[ $state == not-found ]]; then
        return 0
    fi
    systemctl disable --now "$unit"
}

remove_firewall() {
    python3 "$FIREWALL_HELPER" remove --state-dir "$STATE" --interface "$IFACE" --port "$PORT" --vpn-port "$VPN_PORT"
}

preflight_remove() {
    require_owner
    require_remove_tools
    if ! env_file_ok; then
        echo "ENV_FILE must be an absolute regular file without symlinked components; nothing was stopped or removed." >&2
        exit 1
    fi

    if [[ -e $STATE/env.before || -L $STATE/env.before ]]; then
        [[ -f $STATE/env.before && ! -L $STATE/env.before && -r $STATE/env.before ]] || { echo "Invalid environment backup; nothing was stopped or removed." >&2; exit 1; }
        return 0
    fi

    # Detect an invalid or missing Host rule before stopping any service.
    if [[ -f $STATE/env-added ]]; then
        [[ -f $ENV_FILE ]] || { echo "Missing $ENV_FILE; nothing was stopped or removed." >&2; exit 1; }
        local candidate
        candidate=$(mktemp "$TEMP_DIR/env.XXXXXXXXXX")
        if ! cat "$ENV_FILE" > "$candidate"; then
            rm -f "$candidate"
            echo "Could not read $ENV_FILE; nothing was stopped or removed." >&2
            exit 1
        fi
        if ! python3 "$ENV_HELPER" remove --file "$candidate" --host "$PC" >/dev/null; then
            rm -f "$candidate"
            echo "TRUSTED_HOSTS must be fixed before removing the VPN; nothing was stopped or removed." >&2
            exit 1
        fi
        rm -f "$candidate"
    fi
}

remove_all() {
    preflight_remove

    # Stop the relay and tunnel before removing their firewall and Host rule.
    stop_unit carstio-vpn.service
    stop_unit "wg-quick@$IFACE.service"
    stop_unit carstio-vpn-firewall.service
    remove_firewall

    if [[ -e $STATE/env.before || -L $STATE/env.before ]]; then
        python3 "$ENV_HELPER" restore --file "$ENV_FILE" --backup "$STATE/env.before"
    elif [[ -f $STATE/env-added ]]; then
        python3 "$ENV_HELPER" remove --file "$ENV_FILE" --host "$PC"
    fi

    rm -f "$CONF" "$CONF.carstio-new" "$UNIT" "$UNIT.carstio-new"
    rm -f "$FIREWALL_UNIT" "$FIREWALL_UNIT.carstio-new" "$OVERRIDE" "$OVERRIDE.carstio-new"
    rmdir "$OVERRIDE_DIR" 2>/dev/null || true
    rm -f "$STATE/wg-carstio.conf" "$STATE/carstio-vpn-firewall.service"
    rm -f "$STATE/carstio-vpn.service" "$STATE/wg-override.conf"
    rm -f "$STATE/firewall.nft" "$STATE/env-added" "$STATE/env.before" "$STATE/env.before.new" "$STATE/phone.png"
    systemctl daemon-reload
    rm -f "$STATE/owner"
    rmdir "$STATE" 2>/dev/null || echo "Kept $STATE because it contains unrecognized files."
    echo "Carstio VPN removed. Remove the router's UDP $PORT forwarding manually if it is no longer needed."
}

rollback() {
    local status=$?
    if [[ $# -gt 0 ]]; then
        status=$1
    fi
    trap - ERR TERM INT
    echo "Setup failed; removing only files and rules owned by this attempt." >&2
    set +e
    exec 9>/run/carstio-vpn-rollback.lock
    if ! flock -n 9; then
        echo "Another rollback is already running; leaving its cleanup untouched." >&2
        exec 9>&-
        set -e
        return "$status"
    fi
    "$SCRIPT_PATH" --rollback --env-local "$ENV_FILE" --non-interactive
    cleanup_status=$?
    flock -u 9
    exec 9>&-
    set -e
    if [[ $cleanup_status -ne 0 ]]; then
        echo "Automatic cleanup also failed; inspect $STATE before retrying." >&2
    fi
    return "$status"
}

preflight_install() {
    local mode=${1:-install}
    require_tools
    local nftables_state
    nftables_state=$(systemctl is-enabled nftables.service 2>/dev/null || true)
    if [[ $nftables_state != enabled ]]; then
        echo "Enable and start nftables.service before installing the VPN; nothing was changed." >&2
        exit 1
    fi
    if [[ $mode == rekey ]]; then
        owner_ok || { echo "No managed Carstio VPN to rekey; nothing was changed." >&2; exit 1; }
        if ! rekey_state_ok; then
            echo "Unrecognized files in the VPN state or override directory; clean them up before rekeying. Nothing was changed." >&2
            exit 1
        fi
    elif [[ -e $STATE ]]; then
        if owner_ok; then
            echo "Carstio VPN is already managed in $STATE; remove it before creating a new one." >&2
        else
            echo "$STATE exists without Carstio's ownership marker; refusing to overwrite it." >&2
        fi
        exit 1
    fi
    if [[ $mode != rekey ]]; then
        local path
        for path in "$CONF" "$UNIT" "$FIREWALL_UNIT" "$OVERRIDE"; do
            [[ ! -e $path ]] || { echo "Refusing to overwrite existing $path" >&2; exit 1; }
        done
    fi
    if ! env_file_ok; then
        echo "ENV_FILE must be an absolute regular file without symlinked components: $ENV_FILE" >&2
        exit 1
    fi

    if [[ -z $ENDPOINT && $NON_INTERACTIVE -eq 1 ]]; then
        echo "--endpoint is required in non-interactive mode." >&2
        exit 1
    fi
    if [[ -z $ENDPOINT ]]; then
        read -rp "Public IPv4 address or DynDNS name of the router: " ENDPOINT
    fi
    python3 "$DAEMON_HELPER" validate-endpoint "$ENDPOINT"
    if [[ $NON_INTERACTIVE -eq 1 && -z $QR_FILE ]]; then
        echo "--qr-file is required in non-interactive mode so the phone key is not lost." >&2
        exit 1
    fi

    # Any HTTP response below 500 proves that the backend is listening, even if
    # TRUSTED_HOSTS rejects this temporary Host header with a 4xx response.
    local http_code
    if ! http_code=$(curl --noproxy '*' --silent --show-error --max-time 5 \
        --output /dev/null --write-out '%{http_code}' \
        -H 'Host: 127.0.0.1' "http://127.0.0.1:$BACKEND_PORT/login"); then
        echo "Carstio backend is not available on 127.0.0.1:$BACKEND_PORT; nothing was changed." >&2
        exit 1
    fi
    if [[ ! $http_code =~ ^[0-9]{3}$ ]] || (( http_code < 200 || http_code >= 500 )); then
        echo "Unexpected backend HTTP status $http_code; nothing was changed." >&2
        exit 1
    fi
    local candidate
    candidate=$(mktemp "$TEMP_DIR/env.XXXXXXXXXX")
    if ! cat "$ENV_FILE" > "$candidate"; then
        rm -f "$candidate"
        echo "Could not read $ENV_FILE; nothing was changed." >&2
        exit 1
    fi
    if ! python3 "$ENV_HELPER" add --file "$candidate" --host "$PC" >/dev/null; then
        rm -f "$candidate"
        echo "TRUSTED_HOSTS must be fixed before installing the VPN; nothing was changed." >&2
        exit 1
    fi
    rm -f "$candidate"
}

install_all() {
    if [[ ${1:-} != preflighted ]]; then
        preflight_install
    fi
    umask 077
    install -d -m 700 "$STATE" /etc/wireguard
    printf '%s\n' "$IFACE" > "$STATE/owner"
    trap rollback ERR
    trap 'rollback 143; exit 143' TERM
    trap 'rollback 130; exit 130' INT

    local cle_pc cle_tel partagee public_pc public_tel env_status
    if ! cle_pc=$(wg genkey); then
        echo "Could not generate the host key." >&2
        false
    fi
    if ! cle_tel=$(wg genkey); then
        echo "Could not generate the phone key." >&2
        false
    fi
    if ! partagee=$(wg genpsk); then
        echo "Could not generate the preshared key." >&2
        false
    fi
    if ! public_tel=$(wg pubkey <<<"$cle_tel"); then
        echo "Could not derive the phone public key." >&2
        false
    fi
    if ! public_pc=$(wg pubkey <<<"$cle_pc"); then
        echo "Could not derive the host public key." >&2
        false
    fi

    cat > "$STATE/wg-carstio.conf" <<EOF
[Interface]
Address = $PC/32
ListenPort = $PORT
PrivateKey = $cle_pc

[Peer]
# Phone
PublicKey = $public_tel
PresharedKey = $partagee
AllowedIPs = $TEL/32
EOF
    install -m 600 "$STATE/wg-carstio.conf" "$CONF.carstio-new"
    mv "$CONF.carstio-new" "$CONF"
    rm -f "$STATE/wg-carstio.conf"

    local socat_bin python_bin
    if ! socat_bin=$(command -v socat); then
        echo "Could not locate socat." >&2
        false
    fi
    if ! python_bin=$(command -v python3); then
        echo "Could not locate python3." >&2
        false
    fi
    cat > "$STATE/carstio-vpn-firewall.service" <<EOF
[Unit]
Description=Carstio WireGuard firewall
Requires=nftables.service
After=nftables.service
Before=wg-quick@$IFACE.service carstio-vpn.service

[Service]
Type=oneshot
ExecStart=$python_bin $FIREWALL_HELPER apply --state-dir $STATE --interface $IFACE --port $PORT --vpn-port $VPN_PORT
ExecStop=$python_bin $FIREWALL_HELPER remove --state-dir $STATE --interface $IFACE --port $PORT --vpn-port $VPN_PORT
RemainAfterExit=yes

[Install]
WantedBy=multi-user.target
EOF
    cat > "$STATE/carstio-vpn.service" <<EOF
[Unit]
Description=Carstio relay on WireGuard
Requires=wg-quick@$IFACE.service carstio-vpn-firewall.service
After=wg-quick@$IFACE.service carstio-vpn-firewall.service

[Service]
ExecStart=$socat_bin TCP-LISTEN:$VPN_PORT,bind=$PC,fork,reuseaddr TCP:127.0.0.1:$BACKEND_PORT
DynamicUser=yes
Restart=on-failure

[Install]
WantedBy=multi-user.target
EOF
    cat > "$STATE/wg-override.conf" <<EOF
[Unit]
Requires=carstio-vpn-firewall.service
After=carstio-vpn-firewall.service
EOF
    install -d -m 755 "$OVERRIDE_DIR"
    install -m 644 "$STATE/carstio-vpn-firewall.service" "$FIREWALL_UNIT.carstio-new"
    install -m 644 "$STATE/carstio-vpn.service" "$UNIT.carstio-new"
    install -m 644 "$STATE/wg-override.conf" "$OVERRIDE.carstio-new"
    mv "$FIREWALL_UNIT.carstio-new" "$FIREWALL_UNIT"
    mv "$UNIT.carstio-new" "$UNIT"
    mv "$OVERRIDE.carstio-new" "$OVERRIDE"
    rm -f "$STATE/carstio-vpn-firewall.service" "$STATE/carstio-vpn.service" "$STATE/wg-override.conf"

    # Apply and persist only our exact rules, then add the VPN Host.
    python3 "$FIREWALL_HELPER" apply --state-dir "$STATE" --interface "$IFACE" --port "$PORT" --vpn-port "$VPN_PORT"
    cp -a "$ENV_FILE" "$STATE/env.before.new"
    mv "$STATE/env.before.new" "$STATE/env.before"
    if ! env_status=$(python3 "$ENV_HELPER" add --file "$ENV_FILE" --host "$PC"); then
        echo "Could not update TRUSTED_HOSTS; restoring its original content." >&2
        false
    fi
    if [[ $env_status == added ]]; then
        touch "$STATE/env-added"
    fi

    systemctl daemon-reload
    systemctl enable --now carstio-vpn-firewall.service
    systemctl enable --now "wg-quick@$IFACE.service"
    systemctl enable --now carstio-vpn.service

    if ! curl --noproxy '*' --silent --show-error --fail --max-time 8 \
        -H "Host: $PC" "http://$PC:$VPN_PORT/login" >/dev/null; then
        echo "The VPN HTTP probe failed; rolling back this attempt." >&2
        false
    fi

    if [[ -n $QR_FILE ]]; then
        qrencode -t PNG -o "$STATE/phone.png" <<EOF
[Interface]
Address = $TEL/32
PrivateKey = $cle_tel

[Peer]
PublicKey = $public_pc
PresharedKey = $partagee
Endpoint = $ENDPOINT:$PORT
AllowedIPs = $PC/32
PersistentKeepalive = 25
EOF
        install -m 600 "$STATE/phone.png" "$QR_FILE"
        rm -f "$STATE/phone.png"
    else
        qrencode -t ansiutf8 <<EOF
[Interface]
Address = $TEL/32
PrivateKey = $cle_tel

[Peer]
PublicKey = $public_pc
PresharedKey = $partagee
Endpoint = $ENDPOINT:$PORT
AllowedIPs = $PC/32
PersistentKeepalive = 25
EOF
    fi

    rm -f "$STATE/env.before" "$STATE/env.before.new"
    trap - ERR TERM INT
    echo
    echo "Carstio VPN is active. On the router, forward UDP $PORT to this PC."
    echo "Phone configuration: http://$PC:$VPN_PORT (WireGuard tunnel name: carstio)."
    echo "The phone can reach only this PC's HTTP relay; other traffic does not use this tunnel."
    if [[ -n $QR_FILE ]]; then
        echo "QR image written to $QR_FILE. Treat it as a private key."
    fi
}

case "$ACTION" in
    install) install_all ;;
    rekey) preflight_install rekey; remove_all; install_all preflighted ;;
    rollback) remove_all ;;
    remove) remove_all ;;
    firewall-remove) require_owner; require_remove_tools; remove_firewall ;;
esac
