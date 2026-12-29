# Android and WireGuard connection

This guide explains the **Settings → Android connection** screen, the Android application and the privileged host assistant. It covers both the web button and the manual command-line setup.

## 1. How the connection works

```text
Android Carstio app
        |
        | HTTP to 10.13.13.1:8767, inside WireGuard
        v
WireGuard on the phone === UDP 51820 === Router === Internet === Host wg-carstio
                                                                      |
                                                                      | 10.13.13.1:8767
                                                                      v
                                                              socat carstio-vpn.service
                                                                      |
                                                                      | 127.0.0.1:8080
                                                                      v
                                                              Caddy -> PHP Carstio
```

The defaults are:

| Purpose | Default |
|---|---|
| WireGuard interface on the host | `wg-carstio` |
| Host VPN address | `10.13.13.1/32` |
| Phone VPN address | `10.13.13.2/32` |
| Router-facing WireGuard port | UDP `51820` |
| VPN HTTP relay | `10.13.13.1:8767` |
| Carstio backend | `127.0.0.1:8080` |
| Tunnel name expected by the Android app | `carstio` |

This is a **split tunnel**. `AllowedIPs = 10.13.13.1/32` on the phone sends only that address through WireGuard. Other phone traffic keeps its normal route. On the host, owned nftables rules accept WireGuard UDP only from interfaces other than `wg-carstio` and accept the HTTP relay from `wg-carstio`, then drop other input from that interface before broader pre-existing accepts. A separate forward drop prevents the phone from using the tunnel as a gateway.

The web relay and the backend are separate. Existing Compose publishing behavior is preserved (`0.0.0.0` by default). Set `WEB_BIND=127.0.0.1` when only a local reverse proxy or the VPN relay should reach Carstio; review the host firewall before exposing the web port to a LAN.

## 2. Security model

- PHP remains an unprivileged container user. The container is **not** run with `privileged: true`, `NET_ADMIN`, or host `/etc` mounts.
- `carstio-vpn-helper.service` runs as root **on the host**, not in the PHP container. Its daemon, shell script and Python helpers are installed under `/usr/local/libexec/carstio-vpn`, owned by root and not group/world-writable, outside the read-write repository mount. The daemon refuses untrusted files and parents and uses a fixed `PATH`.
- The daemon accepts only `status`, `setup` (including explicit rekey) and `remove`. Requests and responses are size-limited, and subprocesses use fixed argument arrays, never a shell command constructed from web input. Each setup runs in a separate process group; a timeout signals the whole group so rollback can run before a forced kill.
- The socket is `root:carstio-vpn`, mode `0660`, with dedicated GID `45678` by default. Kernel socket permissions authorize that group, including supplementary groups; `SO_PEERCRED` then requires the exact application UID (`1000` by default), not a shared UID-or-GID check.
- The settings routes require `ROLE_ADMIN`; setup/rekey uses Symfony forms and removal requires both confirmation and a CSRF token.
- The QR image contains the phone's **private key**. It is generated locally, returned only in the setup response with `Cache-Control: no-store, private`, and deleted from the host temporary directory after reading. It is not written to the database or application logs. If delivery is interrupted, **Replace tunnel** explicitly rotates the keys and issues a new QR; the old phone configuration stops working.
- Setup keeps a root-only backup of the original environment during the attempt and restores it atomically on failure, even if the mutable operation or ownership marker fails. A non-blocking rollback lock prevents concurrent cleanups, and temporary environment copies live in a private directory removed on exit.
- The APK and its signing key are not committed. APK and source responses are admin-only and `no-store, private`. The source ZIP contains only six explicit public source paths. A small `openat`/`O_NOFOLLOW` reader compiled into the PHP image opens every path component by descriptor and rejects symlinks, hardlinks and traversal; APK and ZIP responses are streamed from memory, with no response temporary pathname that another process could replace.
- Anyone controlling the allowed PHP UID and socket group can request the fixed privileged actions, but cannot modify the root-owned helpers through the repository mount. Protect the admin account, the container and the dedicated socket group accordingly.

## 3. Files involved

| File | Purpose |
|---|---|
| `android/` | Android Java source, manifest template, resources, icon and build script |
| `docker/carstio-vpn.sh` | Host setup/removal, WireGuard keys, systemd units, probes and rollback |
| `docker/carstio_vpn_env.py` | Atomic, format-checked `TRUSTED_HOSTS` update |
| `docker/carstio_vpn_firewall.py` | Exact nftables rules and deletion by handle |
| `docker/carstio_vpn_helper.py` | Peer-checked Unix socket daemon |
| `docker/carstio_safe_read.c` | Descriptor-based no-follow reader for admin downloads |
| `docker/carstio-vpn-helper.service` | systemd unit for the privileged daemon |
| `compose.vpn.yaml` | Optional socket/group override for the PHP container |
| `src/Controller/AndroidController.php` | Admin page, setup/removal, APK and source downloads |
| `src/Service/Android/VpnHelperClient.php` | JSON-line socket client used by PHP |

## 4. Install the host assistant

The following example keeps the application in `/opt/carstio`, installs privileged code in `/usr/local/libexec/carstio-vpn`, and uses application UID `1000` with dedicated socket GID `45678`. Adapt paths and identities to the host. These steps must be performed manually by a host administrator; the web application does not execute them.

### 4.1 Prerequisites

Debian/Ubuntu example:

```bash
sudo apt install wireguard-tools qrencode socat nftables curl python3 util-linux
```

Arch example:

```bash
sudo pacman -S wireguard-tools qrencode socat nftables curl python3 util-linux
```

Check that Carstio answers on its backend and that nftables is already enabled:

```bash
curl -i http://127.0.0.1:8080/login
sudo systemctl enable --now nftables.service
sudo nft list chain inet filter input
sudo nft list chain inet filter forward
```

The setup aborts before changing files if the backend is unavailable, nftables is disabled, either chain is missing, `TRUSTED_HOSTS` has an unsupported format, or `ENV_FILE` is not an absolute regular file with no symlinked components. An empty `TRUSTED_HOSTS=` is supported.

### 4.2 Choose the permitted application identity

Create the dedicated socket group and confirm the application UID:

```bash
sudo groupadd --system --gid 45678 carstio-vpn
getent group carstio-vpn
cd /opt/carstio
docker compose exec app id -u
```

Set `CARSTIO_VPN_UID` in the service to the UID returned by `id -u` (`1000` in the default image). Keep `CARSTIO_VPN_GID=45678` dedicated to this socket; do not reuse a shared user group. The compose `group_add` grants socket permission through a supplementary group, while the daemon independently requires the exact peer UID.

### 4.3 Install root-owned helpers and start the daemon

```bash
cd /opt/carstio
sudo install -d -o root -g root -m 755 /usr/local/libexec/carstio-vpn
sudo install -o root -g root -m 755 docker/carstio-vpn.sh -t /usr/local/libexec/carstio-vpn
sudo install -o root -g root -m 644 docker/carstio_vpn_env.py -t /usr/local/libexec/carstio-vpn
sudo install -o root -g root -m 644 docker/carstio_vpn_firewall.py -t /usr/local/libexec/carstio-vpn
sudo install -o root -g root -m 644 docker/carstio_vpn_helper.py -t /usr/local/libexec/carstio-vpn
sudo install -o root -g root -m 644 docker/carstio-vpn-helper.service -t /etc/systemd/system
```

The unit defaults to `/opt/carstio/.env.local` and the installed paths above. Edit `/etc/systemd/system/carstio-vpn-helper.service` if those paths or identities differ. Do not point it at helpers inside the read-write repository. Check ownership and modes, then start it:

```bash
stat -c '%U %G %a %n' /usr/local/libexec/carstio-vpn/*
sudo systemctl daemon-reload
sudo systemctl enable --now carstio-vpn-helper.service
sudo systemctl status carstio-vpn-helper.service
ls -l /run/carstio-vpn-helper.sock
```

The script must be mode `0755`, the Python files `0644`, all owned by `root:root`, with no group/world write bit. The daemon refuses to start or execute helpers from untrusted paths. The expected socket is `/run/carstio-vpn-helper.sock`, owned by `root:carstio-vpn`, with mode `0660`.

### 4.4 Start PHP with the optional socket override

```bash
cd /opt/carstio
CARSTIO_VPN_GID=45678 sudo docker compose \
  -f compose.yaml -f compose.override.yaml -f compose.vpn.yaml \
  up -d --build
```

`compose.vpn.yaml` is optional and is not used during normal installation. Without it, the settings page remains available but the root action is disabled and the page explains that the assistant is not installed.

## 5. Build and provide the APK

Install JDK 17+, the Android SDK, build-tools `37.0.0`, platform `37.0`, `rsvg-convert` and `zip`, then run:

```bash
cd /opt/carstio
./android/construire.sh
```

The result is `var/appli/carstio.apk`. The settings page serves that exact file at `/settings/android/apk` to administrators.

The build uses these defaults:

- application ID `org.carstio.android`;
- label `Carstio`;
- URL `http://10.13.13.1:8767/` in `android/res/values/carstio.xml`;
- cleartext allowed only for `10.13.13.1` in `android/res/xml/network_security_config.xml`.

If the URL changes, update **both** resource files. Some Android versions handle IP literals in `<domain>` inconsistently; if cleartext is refused on the target device, use a resolvable hostname in both files instead.

`APP_PACKAGE` and `APP_NAME` can customize the application without changing Java sources:

```bash
APP_PACKAGE=org.example.carstio APP_NAME="Example Garage" ./android/construire.sh
```

`APK_OUTPUT` can redirect the result for a test build. `ANDROID_BUILD_TOOLS_VERSION` and `ANDROID_PLATFORM_VERSION` can select another tested SDK installation.

**Back up the signing directory** (`$CARSTIO_KEYS_DIR`, default `~/.local/share/carstio-appli`) privately. An update must keep the same application ID and signing key. Never commit `cle.jks` or `mot-de-passe`.

The **Download Android source code** button creates a ZIP on demand from an explicit allowlist: `MainActivity.java`, `AndroidManifest.xml`, `construire.sh`, `icone.svg`, `res/values/carstio.xml` and `res/xml/network_security_config.xml`. Symlinks and every other local file are excluded. A new public source file must be added deliberately to the controller allowlist. No prebuilt APK, signing material, password, QR image or VPN configuration is included in Git or in that ZIP.

The PHP image compiles `docker/carstio_safe_read.c` as `/usr/local/bin/carstio-safe-read`. For a non-Docker installation, build it with `cc -O2 -Wall -Wextra -Werror docker/carstio_safe_read.c -o /usr/local/bin/carstio-safe-read`, or set `CARSTIO_SAFE_READ_BIN` to another executable path. `tests/safe_read_test.sh` checks regular files and refuses final/parent symlinks, hardlinks and `..` traversal.

## 6. Create the tunnel from the settings page

1. Open **Settings → Android connection** as an administrator.
2. Confirm that the badge says **Assistant ready** or **Tunnel configured**. If it says **Assistant not installed**, follow section 4; the create button is intentionally disabled.
3. Enter the router's public IPv4 address or DNS name, without scheme, port or path.
4. Select **Create tunnel and display QR code**. When a tunnel already exists, the button becomes **Replace tunnel and display new QR code** and explicitly rotates the credentials.
5. The host script performs preflight checks, creates root-only keys and units, applies the exact firewall rules, updates `TRUSTED_HOSTS` atomically, starts the services and probes Carstio over the VPN address. A failure triggers removal of the items owned by that attempt.
6. Scan the displayed QR code **once**. It is not stored and cannot be shown again after the response.

If the response is interrupted after the host created the tunnel, use **Replace tunnel** to rotate the keys and obtain a new QR. Rekeying first validates all replacement prerequisites, including install tools, backend, endpoint and `TRUSTED_HOSTS`; a failed preflight leaves the working old tunnel untouched. Only then is the old configuration removed. The previous phone configuration will no longer work after a successful rekey, and the router's UDP forwarding remains unchanged.

The host journal is the first place to inspect after a failure:

```bash
sudo journalctl -u carstio-vpn-helper.service -n 100 --no-pager
sudo journalctl -u carstio-vpn-firewall.service -n 100 --no-pager
sudo journalctl -u wg-quick@wg-carstio.service -n 100 --no-pager
sudo journalctl -u carstio-vpn.service -n 100 --no-pager
```

## 7. Configure the phone and router

1. Install the official WireGuard app from <https://www.wireguard.com/install/>.
2. In WireGuard's advanced settings, enable **Allow remote control apps**. This is required for the Android app's explicit Activate/Deactivate actions.
3. Scan the QR code once and name the tunnel exactly **`carstio`**. On first use, the Carstio app asks for this name instead of guessing; this also avoids breaking upgrades from versions that used `Carstio` with a capital C.
4. On the router, forward **UDP 51820** to the host's normal LAN address. Do not forward it to `10.13.13.1`, which exists only inside the VPN. Carstio cannot create or remove this router rule.
5. Download and install the APK from the settings page. Android may ask permission to install from this source.
6. Open Carstio, choose **Tunnel… → Activer**, and wait for **Carstio joignable**.

The two indicators have different meanings:

- **VPN détecté** only means that Android reports some VPN interface. It does not identify the tunnel or prove a handshake.
- **Carstio joignable** means that a currently valid VPN interface returned HTTP 200 for `/login`, with Carstio's `_username` and `_password` fields, through a timeout-bound request without redirects. Only VPN networks are probed, never the default LAN network. The app binds its process before loading the WebView, ignores stale asynchronous results, and unbinds and clears the page if that network disappears.

**Commande envoyée à WireGuard** confirms only that the broadcast was sent. The app does not claim to know the tunnel's real state because WireGuard's public control intents do not provide a per-tunnel state query.

The HTTP login marker is not cryptographic server authentication. The default configuration relies on selecting the correct WireGuard tunnel and its authenticated peer. To defend against a hostile VPN or network, use an HTTPS URL with a validated hostname and trusted certificate in both Android resource files.

Downloads are performed inside the app through the currently verified VPN network, without redirects. Session cookies are not forwarded to Android's separate DownloadManager process.

## 8. Manual command-line alternative

The same host script can be used without the web page:

```bash
sudo /usr/local/libexec/carstio-vpn/carstio-vpn.sh \
  --endpoint vpn.example.com \
  --env-local /opt/carstio/.env.local
```

In interactive mode it displays the QR code in the terminal. For a root-only PNG file:

```bash
sudo install -d -o root -g root -m 700 /run/carstio-vpn
sudo /usr/local/libexec/carstio-vpn/carstio-vpn.sh \
  --endpoint vpn.example.com \
  --qr-file /run/carstio-vpn/phone.png \
  --env-local /opt/carstio/.env.local \
  --non-interactive
```

Treat that PNG as a private key and delete it after use.

## 9. Remove the tunnel

Use the confirmed removal form in the settings page, or run:

```bash
sudo /usr/local/libexec/carstio-vpn/carstio-vpn.sh --retirer --env-local /opt/carstio/.env.local
```

Removal stops the relay, WireGuard and firewall units; deletes only rules with Carstio's exact comments; removes the host alternative only if this script added it; and deletes only files covered by `/etc/carstio-vpn/owner`. It validates `TRUSTED_HOSTS` before stopping services, does not require install-only tools such as `qrencode` or `socat`, and removes known key-bearing `.carstio-new` and state temporary files before removing the ownership marker. If an attempt backup exists, it restores that original environment atomically instead of relying only on the ownership marker. Incomplete cleanup retains the marker and backup for inspection and retry.

It does **not** change the router's UDP forwarding. Remove that forwarding manually if it is no longer needed. Unknown files or a missing ownership marker cause a refusal rather than deletion. A state directory containing unrecognized files is retained for inspection.

## 10. Configuration reference

These variables are set by the host administrator, never by web input:

| Variable | Default | Purpose |
|---|---|---|
| `CARSTIO_WG_PORT` | `51820` | WireGuard UDP port |
| `CARSTIO_VPN_PC` | `10.13.13.1` | Host VPN address |
| `CARSTIO_VPN_PHONE` | `10.13.13.2` | Phone VPN address |
| `CARSTIO_VPN_PORT` | `8767` | VPN HTTP relay port |
| `CARSTIO_BACKEND_PORT` | `8080` | Local Carstio backend port |
| `WEB_BIND` | `0.0.0.0` | Compose web bind address; use `127.0.0.1` to disable direct LAN access |
| `WEB_PORT` | `8080` | Compose web host port |
| `CARSTIO_VPN_SOCKET` | `/run/carstio-vpn-helper.sock` | Helper socket used by PHP and the daemon |
| `CARSTIO_VPN_SCRIPT` | `/usr/local/libexec/carstio-vpn/carstio-vpn.sh` | Root-owned host setup script |
| `CARSTIO_VPN_ENV_FILE` | `/opt/carstio/.env.local` | Host environment file updated atomically |
| `CARSTIO_VPN_QR_DIR` | `/run/carstio-vpn` | Root-only temporary QR directory |
| `CARSTIO_VPN_UID` | `1000` | Exact application UID required by `SO_PEERCRED` |
| `CARSTIO_VPN_GID` | `45678` | Dedicated socket group used by the daemon and Compose override |

When changing addresses or ports, also update the Android URL, its network security config, the helper unit environment and the router forwarding.

## 11. Troubleshooting

| Symptom | Checks |
|---|---|
| Create button is disabled | Daemon unit active, socket exists, dedicated socket GID granted to PHP, exact application UID matches, `compose.vpn.yaml` enabled |
| Setup returns an error | Host journal, root-owned helper paths/modes, backend on `127.0.0.1:8080`, nftables input/forward chains, `TRUSTED_HOSTS` format |
| Final HTTP probe fails | `TRUSTED_HOSTS` contains the VPN host, relay unit active, backend port matches `CARSTIO_BACKEND_PORT` |
| Phone never connects | Router UDP forwarding, public endpoint, host firewall, `sudo wg show` |
| App says command sent but nothing changes | WireGuard remote-control setting and exact tunnel name |
| App says Carstio is unreachable | PC awake, WireGuard handshake, relay and backend units, correct URL/port |
| HTTP cleartext is blocked | Update both Android resource files; use a hostname if the device mishandles an IP literal |
| Android refuses an update | Same application ID and same signing key as the installed APK |

## 12. Verification and limits

CI runs Python unit tests for the env, firewall and daemon helpers, including a real Unix-socket regression test and process-group timeout test, plus Shell/Python syntax checks and the compiled safe-reader tests. PHPUnit covers the socket client, admin controller, rekey and source-path checks. The APK build script supports repeatable builds with temporary signing keys and paths containing spaces; CI does not build the APK or run instrumented Android network tests.

These tests do not prove a real WireGuard handshake, Android behavior on a physical device, or compatibility with every host firewall. Rootless container UID mapping also cannot reproduce every host ownership case. After installing the host assistant, perform one controlled end-to-end test with a test phone and review `nft list ruleset` before using the connection for real data.
