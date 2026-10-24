#!/bin/bash
# Apply NetBird settings for a single profile.
#
# Usage: apply.sh <profile-name> [mode]
#   mode = reregister | reconnect | ensure   (default: ensure)
#
# Called by action.php's "save" handler after it has written the global
# netbird.cfg and the per-profile credential cfg (profiles/<name>.cfg). Restart
# the daemon only when its lazy connection override differs, then select the
# target profile and run `up` with that profile's own credentials. Selecting
# before `up` is what keeps profiles from crossing.
#
# Modes (NetBird ignores most setting changes on an already-connected profile):
#   reregister — management URL or hostname changed. These are baked into the
#                profile at registration, so tear it down and recreate it before
#                `up`. NetBird won't remove the active profile, so we park on a
#                short-lived temp profile while removing/recreating the target.
#   reconnect  — pre-shared key changed. `down` first so the following `up`
#                re-applies it (a plain `up` on a live profile is a no-op).
#   ensure     — no credential change. Just select + up (no disconnect).
#
# Concurrency: we hold an flock for the whole run so two rapid applies (or an
# apply racing a Connect/Switch from action.php) serialize instead of cancelling
# each other. Result of the run is written to RESULT_FILE for the UI to poll.

. /usr/local/emhttp/plugins/netbird/include/log.sh 2>/dev/null || log() { echo "$*" ; }
# Reload nginx onto wt0 without dropping the LAN listen addresses. Optional so
# a partial install still connects; the installer writes the same interfaces.
if [ -f /usr/local/emhttp/plugins/netbird/scripts/webgui-listen.sh ]; then
    # shellcheck disable=SC1091
    . /usr/local/emhttp/plugins/netbird/scripts/webgui-listen.sh
fi
# Strict post-quantum safety net (Rosenpass and ML-KEM), shared with the
# watchdog the Connect / profile switch / boot paths fire. If it's missing we
# refuse to arm a strict mode at all (see the post-quantum flags below) rather
# than connect in the one mode that can strand this host with nothing able to
# undo it.
RP_GUARD_OK=0
if [ -r /usr/local/emhttp/plugins/netbird/include/rosenpass.sh ] \
    && [ -r /usr/local/emhttp/plugins/netbird/include/handshake.php ]; then
    . /usr/local/emhttp/plugins/netbird/include/rosenpass.sh
    RP_GUARD_OK=1
else
    log "WARN: post-quantum verification files missing; strict modes will be downgraded to permissive."
    pq_guard() {
        if [ "${ENABLE_ROSENPASS:-0}" = "1" ] || [ "${ENABLE_PQ_MLKEM:-0}" = "strict" ]; then
            RP_GUARD_MSG="connected permissively; strict not armed because verification is unavailable"
        else
            RP_GUARD_MSG="connected"
        fi
        return 0
    }
fi

PROFILE="$1"
MODE="${2:-ensure}"
if [ -z "$PROFILE" ]; then
    log "apply.sh: no profile name given; nothing to apply."
    exit 1
fi

NB=/usr/local/sbin/netbird
DEFAULT_CFG=/usr/local/emhttp/plugins/netbird/default.cfg
GLOBAL_CFG=/boot/config/plugins/netbird/netbird.cfg
PROFILE_CFG="/boot/config/plugins/netbird/profiles/${PROFILE}.cfg"
LOCK_FILE=/var/run/netbird-apply.lock
RESULT_FILE=/var/run/netbird-apply-result.json
HTTP_SOCK=/var/run/netbird-http.sock

# Query the daemon's JSON gateway (NetBird >= 0.75, rc.netbird starts it with
# --enable-json-socket). $1 = method, $2 = JSON body (default {}). Prints the
# response body; fails when the gateway socket isn't up so callers can fall
# back to scraping CLI text.
nb_api() {
    [ -S "$HTTP_SOCK" ] || return 1
    _body="${2:-}"
    [ -n "$_body" ] || _body='{}'
    curl -sf --max-time 3 --unix-socket "$HTTP_SOCK" \
         -H 'Content-Type: application/json' -d "$_body" \
         "http://localhost/daemon.DaemonService/$1" 2>/dev/null
}

# Record the outcome for the UI poller. $1 = true|false|null, $2 = short message.
# All values are controlled (profile name is validated upstream; messages are
# literals) so the hand-built JSON is safe.
write_result() {
    printf '{"profile":"%s","ok":%s,"ts":%s,"message":"%s"}\n' \
        "$PROFILE" "$1" "$(date +%s)" "$2" > "$RESULT_FILE" 2>/dev/null
}

# Once a first-time connection creates wt0, reload nginx so the Unraid WebGUI
# binds to the NetBird address added to network-extra.cfg by the installer. The
# watcher closes the apply lock descriptor so it cannot delay another operation.
reload_nginx_when_wt0_ready() {
    (
        exec 9>&-
        for _ in $(seq 1 15); do
            # ip -4 addr show exits 0 for wt0 with no IPv4; wait for the address.
            if [ -n "$(ip -4 -o addr show dev wt0 2>/dev/null)" ]; then
                if command -v nb_reload_nginx_keep_lan >/dev/null 2>&1; then
                    nb_reload_nginx_keep_lan
                else
                    /etc/rc.d/rc.nginx reload >/dev/null 2>&1
                fi
                exit 0
            fi
            sleep 2
        done
    ) >/dev/null 2>&1 </dev/null &
}

# Serialize with other applies / connect actions.
exec 9>"$LOCK_FILE"
if ! flock -w 90 9 ; then
    log "apply.sh: lock busy after 90s; aborting apply for '$PROFILE'."
    write_result false "another operation was in progress"
    exit 1
fi

write_result null "applying"

# Global daemon options. Packaged defaults make a missing persistent cfg
# disabled, matching rc.netbird and the Settings page.
if [ -f "$DEFAULT_CFG" ]; then
    # shellcheck disable=SC1090
    . "$DEFAULT_CFG"
fi
if [ -f "$GLOBAL_CFG" ]; then
    # shellcheck disable=SC1090
    . "$GLOBAL_CFG"
fi

if [ "$ENABLE_NETBIRD" = "0" ] || [ "$ENABLE_NETBIRD" = "false" ]; then
    log "Settings disabled NetBird; stopping daemon."
    /etc/rc.d/rc.netbird stop
    write_result true "NetBird disabled; daemon stopped"
    exit 0
fi

# Per-profile credentials (override any legacy values sourced from the global cfg).
# A setup key is only needed to register (enforced by action.php's save on initial
# setup / re-register); reconnects reuse the stored identity, so no key guard here.
MANAGEMENT_URL="" ; SETUP_KEY="" ; HOSTNAME="" ; PRESHARED_KEY=""
if [ -f "$PROFILE_CFG" ]; then
    # shellcheck disable=SC1090
    . "$PROFILE_CFG"
fi

# Compare the actual startup environment, not the previous saved cfg: a failed
# apply must be retryable, and a no-op save must leave a healthy daemon alone.
# Include the variable name so an empty override differs from an unset one.
LAZY_ENV=""
case "${LAZY_CONNECTION:-auto}" in
    on|off) LAZY_ENV="NB_LAZY_CONN=$LAZY_CONNECTION" ;;
esac
DAEMON_PIDS=$(/usr/bin/pgrep -f "^${NB} service run")
RESTART_DAEMON=0
for pid in $DAEMON_PIDS; do
    if [ ! -r "/proc/$pid/environ" ] \
        || [ "$(tr '\0' '\n' < "/proc/$pid/environ" | grep '^NB_LAZY_CONN=')" != "$LAZY_ENV" ]; then
        RESTART_DAEMON=1
    fi
done
if [ "$RESTART_DAEMON" = "1" ]; then
    log "Lazy connection override changed; restarting daemon."
    if ! /etc/rc.d/rc.netbird restart; then
        write_result false "could not restart NetBird to apply lazy connections"
        exit 1
    fi
elif [ -z "$DAEMON_PIDS" ]; then
    log "Daemon not running; starting it."
    if ! /etc/rc.d/rc.netbird start; then
        write_result false "could not start NetBird"
        exit 1
    fi
fi

# Wait for the daemon socket before talking to it.
for _ in $(seq 1 20); do
    [ -S /var/run/netbird.sock ] && break
    sleep 0.5
done

# Ensure mode with nothing to change: if this profile is already the active one
# and the daemon is connected, there's nothing to apply — skip the select+up so
# a no-op save doesn't needlessly bounce the connection.
if [ "$MODE" = "ensure" ]; then
    # Prefer the JSON gateway for both checks; fall back to scraping CLI text
    # when the daemon predates it or was started without the socket.
    ACTIVE=$(nb_api GetActiveProfile | sed -n 's/.*"profileName":"\([^"]*\)".*/\1/p')
    # Share the WebGUI's parser for both NAME/ACTIVE tables and older CLI lists.
    [ -n "$ACTIVE" ] || ACTIVE=$(php -r '
        require "/usr/local/emhttp/plugins/netbird/include/common.php";
        foreach (Netbird\listProfilesCli() as $profile) {
            if ($profile["active"]) { echo $profile["name"]; break; }
        }
    ' 2>/dev/null)
    # getFullPeerStatus is required: without it the daemon omits fullStatus
    # (and with it managementState) from the response entirely.
    STATUS_JSON=$(nb_api Status '{"getFullPeerStatus":true}')
    if [ -n "$STATUS_JSON" ]; then
        # protojson omits false booleans, so "connected":true is only ever
        # present inside managementState when management really is connected.
        MGMT_UP=$(printf '%s' "$STATUS_JSON" | grep -o '"managementState":{[^}]*}' | grep -c '"connected":true')
    else
        MGMT_UP=$("$NB" status 2>/dev/null | grep -c "Management: Connected")
    fi
    if [ "$ACTIVE" = "$PROFILE" ] && [ "$MGMT_UP" -ge 1 ]; then
        log "No credential change and '$PROFILE' already active+connected; nothing to apply."
        if [ "$RESTART_DAEMON" = "1" ]; then
            write_result true "lazy connections applied (connected)"
        else
            write_result true "no change (already connected)"
        fi
        exit 0
    fi
fi

TMP=""
case "$MODE" in
    reregister)
        # Management URL / hostname changed: recreate the profile so `up`
        # registers fresh. Park on a temp profile so we can remove the target.
        log "Registration settings changed; re-registering profile '$PROFILE'."
        "$NB" down >/dev/null 2>&1
        TMP="__nbreset_$$"
        "$NB" profile add "$TMP"        >/dev/null 2>&1
        "$NB" profile select "$TMP"     >/dev/null 2>&1
        "$NB" profile remove "$PROFILE" >/dev/null 2>&1
        "$NB" profile add "$PROFILE"    >/dev/null 2>&1
        ;;
    reconnect)
        # Pre-shared key changed: disconnect so the next `up` re-applies it.
        log "Credentials changed; reconnecting profile '$PROFILE'."
        "$NB" down >/dev/null 2>&1
        sleep 1
        ;;
    *)
        : # ensure: nothing extra
        ;;
esac

# Select the target profile so the subsequent `up` can't connect another one.
log "Selecting profile '$PROFILE'."
SEL=$("$NB" profile select "$PROFILE" 2>&1)
SRC=$?
if [ "$SRC" -ne 0 ]; then
    log "profile select '$PROFILE' failed (rc=$SRC): $SEL"
fi

# Drop the temp parking profile now that the target is active again.
if [ -n "$TMP" ]; then
    "$NB" profile remove "$TMP" >/dev/null 2>&1
fi

# Bring the profile up with its own credentials (bounded so a failing login's
# retry/backoff can't hang forever).
UP_ARGS="up"
[ -n "$MANAGEMENT_URL" ] && UP_ARGS="$UP_ARGS --management-url $MANAGEMENT_URL"
[ -n "$SETUP_KEY" ]      && UP_ARGS="$UP_ARGS --setup-key $SETUP_KEY"
[ -n "$HOSTNAME" ]       && UP_ARGS="$UP_ARGS --hostname $HOSTNAME"
[ -n "$PRESHARED_KEY" ]  && UP_ARGS="$UP_ARGS --preshared-key $PRESHARED_KEY"
# NetBird's built-in SSH server (host-wide global toggle from netbird.cfg).
# Unraid is root-operated, so also permit root login (refused otherwise).
[ "$ENABLE_SSH" = "1" ]  && UP_ARGS="$UP_ARGS --allow-server-ssh --enable-ssh-root"
# Post-quantum protection (host-wide global choice from netbird.cfg). ML-KEM and
# Rosenpass are mutually exclusive, and the Settings page stores one choice
# across ENABLE_PQ_MLKEM ("0" | "permissive" | "strict") and ENABLE_ROSENPASS
# ("0" | "permissive" | "1" = strict). Explicit booleans for every mechanism this
# NetBird has, so switching one off or over actually takes effect: NetBird
# remembers the last flag values on the profile otherwise (same as
# --disable-dns), and a remembered ML-KEM would silently switch Rosenpass off.
# ML-KEM flags only reach a NetBird that has them; `up` rejects unknown flags.
MLKEM_OK=0
"$NB" up --help 2>/dev/null | grep -q -- '--enable-pq-mlkem' && MLKEM_OK=1
case "$ENABLE_PQ_MLKEM" in
    permissive|strict) ENABLE_ROSENPASS=0 ;;
    *)                 ENABLE_PQ_MLKEM=0 ;;
esac
if [ "$ENABLE_PQ_MLKEM" != "0" ] && [ "$MLKEM_OK" != "1" ]; then
    log "WARN: ML-KEM is selected but this NetBird has no --enable-pq-mlkem; connecting without post-quantum protection."
    ENABLE_PQ_MLKEM=0
fi
case "$ENABLE_ROSENPASS" in
    1)          if [ "$RP_GUARD_OK" = "1" ]; then
                    UP_ARGS="$UP_ARGS --enable-rosenpass=true --rosenpass-permissive=false"
                else
                    # No guard to recover a lockout, so don't create one.
                    UP_ARGS="$UP_ARGS --enable-rosenpass=true --rosenpass-permissive=true"
                fi ;;
    permissive) UP_ARGS="$UP_ARGS --enable-rosenpass=true --rosenpass-permissive=true" ;;
    *)          UP_ARGS="$UP_ARGS --enable-rosenpass=false --rosenpass-permissive=false" ;;
esac
if [ "$MLKEM_OK" = "1" ]; then
    case "$ENABLE_PQ_MLKEM" in
        strict)     if [ "$RP_GUARD_OK" = "1" ]; then
                        UP_ARGS="$UP_ARGS --enable-pq-mlkem=true --pq-mlkem-strict=true"
                    else
                        # No guard to recover a lockout, so don't create one.
                        UP_ARGS="$UP_ARGS --enable-pq-mlkem=true --pq-mlkem-strict=false"
                    fi ;;
        permissive) UP_ARGS="$UP_ARGS --enable-pq-mlkem=true --pq-mlkem-strict=false" ;;
        *)          UP_ARGS="$UP_ARGS --enable-pq-mlkem=false --pq-mlkem-strict=false" ;;
    esac
fi

# Guard against a stale NetBird-managed /etc/resolv.conf surviving an ungraceful
# shutdown (reboot, SIGKILL, array stop). If it points only at NetBird's own
# embedded resolver (100.64.0.0/10) while the daemon is down, the host can't
# resolve anything -- including the management domain -- so `up` fails with a
# connect timeout (issue #2, ungraceful-exit case). If the current resolv.conf
# has no usable upstream, recover one before connecting: prefer NetBird's saved
# original, else fall back to public resolvers. Runs regardless of MANAGE_DNS,
# since with --disable-dns NetBird won't fix a stale file on its own.
nb_cgnat='^100\.(6[4-9]|[7-9][0-9]|1[0-1][0-9]|12[0-7])\.'
nb_has_usable_upstream() { # $1=file; 0 if it lists a nameserver outside 100.64/10
    sed -nE 's/^[[:space:]]*nameserver[[:space:]]+([^[:space:]#]+).*/\1/p' "$1" 2>/dev/null \
        | grep -qvE "$nb_cgnat"
}
if [ -r /etc/resolv.conf ] && ! nb_has_usable_upstream /etc/resolv.conf; then
    if [ -r /etc/resolv.conf.original.netbird ] && nb_has_usable_upstream /etc/resolv.conf.original.netbird; then
        cp -a /etc/resolv.conf.original.netbird /etc/resolv.conf \
            && log "Recovered /etc/resolv.conf from .original.netbird (no usable upstream; issue #2)."
    else
        cp -a /etc/resolv.conf "/etc/resolv.conf.preNB.$(date +%s)" 2>/dev/null
        printf '# Written by netbird-unraid recovery (issue #2)\nnameserver 1.1.1.1\nnameserver 8.8.8.8\n' > /etc/resolv.conf \
            && log "WARN: no usable upstream in resolv.conf or saved original; wrote fallback (1.1.1.1/8.8.8.8) (issue #2)."
    fi
fi

# DNS management (host-wide global toggle from netbird.cfg). Default manages DNS
# (NetBird's embedded resolver rewrites /etc/resolv.conf); MANAGE_DNS=0 passes
# --disable-dns so NetBird leaves host DNS alone (issue #2). Explicit boolean so
# toggling back on re-enables it rather than keeping the profile's last value.
if [ "$MANAGE_DNS" = "0" ] || [ "$MANAGE_DNS" = "false" ]; then
    UP_ARGS="$UP_ARGS --disable-dns=true"
else
    UP_ARGS="$UP_ARGS --disable-dns=false"
    # Unraid's rc.inet1 writes resolv.conf with inline comments on each line,
    # e.g. "nameserver 1.1.1.1  # eth0:v4". NetBird can't parse a nameserver off
    # a commented line, so it captures zero upstreams and its resolver refuses
    # ordinary lookups (issue #2). Strip the trailing comments off nameserver
    # lines just before `up` so NetBird records the real upstreams and split DNS
    # works out of the box. The comments are informational only. Skipped when DNS
    # management is off (NetBird leaves resolv.conf alone in that case).
    if grep -qE '^[[:space:]]*nameserver[[:space:]]+[^[:space:]#]+[[:space:]]*#' /etc/resolv.conf 2>/dev/null; then
        if cp -a /etc/resolv.conf "/etc/resolv.conf.preNB.$(date +%s)" 2>/dev/null \
           && sed -i -E 's/^([[:space:]]*nameserver[[:space:]]+[^[:space:]#]+).*/\1/' /etc/resolv.conf 2>/dev/null; then
            log "Stripped inline comments from /etc/resolv.conf nameserver lines (issue #2)."
        else
            log "WARN: could not sanitize /etc/resolv.conf; DNS forwarding may not work (issue #2)."
        fi
    fi
fi

log "Running: netbird up (profile '$PROFILE', mode '$MODE')"
OUT=$(timeout 90 "$NB" $UP_ARGS 2>&1)
RC=$?
echo "$OUT" >> /var/log/netbird-utils.log
if [ "$RC" -eq 0 ]; then
    log "netbird up succeeded for profile '$PROFILE'."
    reload_nginx_when_wt0_ready
    pq_guard "$UP_ARGS"
    case $? in
        0) write_result true  "$RP_GUARD_MSG" ;;
        1) write_result true  "$RP_GUARD_MSG" ;;
        *) write_result false "$RP_GUARD_MSG" ;;
    esac
elif [ "$RC" -eq 124 ]; then
    log "netbird up timed out for profile '$PROFILE' after 90s."
    write_result false "timed out connecting (check management URL / setup key)"
else
    log "netbird up failed (rc=$RC) for profile '$PROFILE': $OUT"
    write_result false "up failed (rc=$RC)"
fi
