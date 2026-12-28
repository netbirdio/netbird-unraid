#!/bin/sh
# Keep Docker containers from using this server's NetBird connection, when
# BLOCK_CONTAINERS is on. Safe to run repeatedly.
#
# Usage: container-block.sh [remove]
#
# Only new connections from a container to a NetBird peer are dropped. Replies
# still pass, so peers can keep opening published container ports.
#
# The rules sit in the mangle table: Docker rebuilds its own filter chains when
# it starts, and NetBird puts accept rules ahead of DOCKER-USER.

PATH=/usr/local/sbin:/usr/sbin:/sbin:/usr/local/bin:/usr/bin:/bin
export PATH

CHAIN=NB-UNRAID-BLOCK
IFACE=wt0
# docker0 is the default bridge, br-<id> are custom networks. Unraid's own
# br0 does not match.
BRIDGES="docker0 br-+"

. /usr/local/emhttp/plugins/netbird/include/log.sh 2>/dev/null || log() { echo "$*" ; }

ensure_rules() { # $1 = iptables|ip6tables
    ipt="$1 -w 10 -t mangle"
    $ipt -S "$CHAIN" >/dev/null 2>&1 || $ipt -N "$CHAIN" || return 1
    for bridge in $BRIDGES; do
        $ipt -C "$CHAIN" -i "$bridge" -m conntrack --ctstate NEW -j DROP 2>/dev/null \
            || $ipt -A "$CHAIN" -i "$bridge" -m conntrack --ctstate NEW -j DROP || return 1
    done
    $ipt -C FORWARD -o "$IFACE" -j "$CHAIN" 2>/dev/null \
        || $ipt -I FORWARD 1 -o "$IFACE" -j "$CHAIN"
}

remove_rules() { # $1 = iptables|ip6tables
    ipt="$1 -w 10 -t mangle"
    command -v "$1" >/dev/null 2>&1 || return 0
    # List the whole table: it succeeds without our chain, so an error here is
    # a real failure. The exception is exit code 3: the kernel has no such
    # table (IPv6 support can be partial), so there is nothing to remove.
    rules=$($ipt -S 2>&1)
    case $? in
        0) ;;
        3) return 0 ;;
        *) log "$1: $rules"; return 1 ;;
    esac
    printf '%s\n' "$rules" | grep -qxF -e "-N $CHAIN" || return 0
    while $ipt -D FORWARD -o "$IFACE" -j "$CHAIN" 2>/dev/null; do :; done
    $ipt -F "$CHAIN" && $ipt -X "$CHAIN"
}

# Daemon start and Settings can both run this. Take the lock before reading the
# settings, so the last run always applies the latest saved choice.
exec 8>/var/run/netbird-container-block.lock
if ! flock -w 60 8; then
    log "ERROR: container block rules are locked by another run; not updated."
    exit 1
fi

ENABLE_NETBIRD=0
BLOCK_CONTAINERS=0
[ -f /usr/local/emhttp/plugins/netbird/default.cfg ] && . /usr/local/emhttp/plugins/netbird/default.cfg
[ -f /boot/config/plugins/netbird/netbird.cfg ] && . /boot/config/plugins/netbird/netbird.cfg

action=remove_rules
if [ "$1" != "remove" ] && [ "$ENABLE_NETBIRD" = "1" ] && [ "$BLOCK_CONTAINERS" = "1" ]; then
    action=ensure_rules
fi

rc=0
$action iptables || rc=1
# Without IPv6 in the kernel there is nothing to block, and ip6tables fails.
if [ -e /proc/net/if_inet6 ]; then
    $action ip6tables || rc=1
fi
[ "$rc" -eq 0 ] || log "ERROR: could not update the container block rules ($action)."
exit "$rc"
