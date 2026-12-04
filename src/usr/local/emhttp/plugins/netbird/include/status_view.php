<?php
try {
$docroot = $docroot ?? $_SERVER['DOCUMENT_ROOT'] ?: '/usr/local/emhttp';
require_once "{$docroot}/plugins/netbird/include/common.php";

$cfg       = Netbird\readCfg();
$enableCfg = strtolower(trim((string) ($cfg['ENABLE_NETBIRD'] ?? '0')));
$enabled   = !in_array($enableCfg, ['0', 'false'], true);
$running   = Netbird\daemonRunning();
$daemonReady = $enabled && $running && file_exists('/var/run/netbird.sock');
$status    = $daemonReady ? Netbird\statusJson() : null;

// Whether the plugin lets NetBird manage host DNS (MANAGE_DNS, default on).
$manageDns = ($cfg['MANAGE_DNS'] ?? '1') === '1';

// Post-quantum health. Protection is negotiated pairwise, so a peer running a
// strict mode refuses traffic with peers that don't run the same mechanism --
// while NetBird still reports those peers as "Connected". That leaves a
// live-looking tunnel carrying nothing, which is invisible unless we say so, and
// it can strand a headless host (the setting persists on flash across reboots).
// Flag the signature: a strict mode, peers connected, no recent post-quantum
// handshake. The mechanism comes from status, not the saved setting: the
// account's minimum ML-KEM mode can raise it, and ML-KEM switches Rosenpass off.
$pqLocal      = Netbird\pqMode($cfg);
$pqInEffect   = $status ? Netbird\pqModeInEffect($status) : 'off';
// Why the daemon runs stricter than the saved choice, if it does (see
// mlkemRaiseCause). The profile lookup only runs in that case.
$pqRaise      = Netbird\mlkemStricter($pqInEffect, $pqLocal)
    ? Netbird\mlkemRaiseCause($pqLocal, $pqInEffect, Netbird\mlkemStoredMode()) : '';
$pqConnected  = 0;
$pqProtected  = 0;
$pqHandshaken = 0;
foreach (($status['peers']['details'] ?? []) as $pqPeer) {
    if (($pqPeer['status'] ?? '') !== 'Connected') {
        continue;
    }
    $pqConnected++;
    if (!empty($pqPeer['quantumResistance'])) {
        $pqProtected++;
    }
    if (Netbird\hasRosenpassHandshake($pqPeer)) {
        $pqHandshaken++;
    }
}
$pqStalled = str_ends_with($pqInEffect, '-strict') && $pqConnected > 0 && $pqHandshaken === 0;
// ML-KEM chosen, but this NetBird can't run it (only after a downgrade).
$pqUnsupported = $status && str_starts_with($pqLocal, 'mlkem-') && $pqInEffect === 'off' && !Netbird\mlkemSupported();

// The host's live resolver, so issue #2 ("NetBird took over my DNS") is visible
// at a glance: when management is on, NetBird rewrites this to point at its own
// embedded resolver. Parse the nameserver lines out of /etc/resolv.conf.
$resolvNs = [];
$resolvRaw = @file_get_contents('/etc/resolv.conf');
if ($resolvRaw !== false && preg_match_all('/^\s*nameserver\s+(\S+)/mi', $resolvRaw, $m)) {
    $resolvNs = $m[1];
}

$rawStatus = '';
if ($daemonReady && !$status) {
    [$rc, $out] = Netbird\nb(['status'], 3);
    $rawStatus  = $out;
}
?>

<style>
    .nb-card { padding: 10px 14px; border: 1px solid var(--panel-bdr); border-radius: 4px; margin-bottom: 12px; }
    .nb-card h3 { margin-top: 0; margin-bottom: 8px; }
    .nb-grid { display: grid; grid-template-columns: max-content 1fr; gap: 4px 16px; }
    .nb-grid > div:nth-child(odd) { font-weight: 600; color: var(--text-muted, #555); }
    .nb-table { width: 100%; border-collapse: collapse; margin-top: 8px; font-size: 0.95em; }
    .nb-table th, .nb-table td { padding: 6px 8px; text-align: left; border-bottom: 1px solid var(--panel-bdr); vertical-align: top; }
    .nb-table th { background: rgba(0,0,0,0.04); }
    .nb-ok    { color: #2eaa2e; font-weight: 600; }
    .nb-warn  { color: #d39e00; font-weight: 600; }
    .nb-bad   { color: #c8331f; font-weight: 600; }
    .nb-muted { color: var(--text-muted, #888); }
    .nb-actions input { margin-right: 8px; }
    .nb-pill { display: inline-block; padding: 1px 8px; border-radius: 999px; background: rgba(0,0,0,0.06); font-size: 0.85em; margin-right: 4px; }
    code.nb-mono { font-family: var(--mono-font, monospace); }
    .nb-reveal { cursor: pointer; user-select: none; opacity: 0.7; margin-left: 6px; }
    .nb-reveal:hover { opacity: 1; }
    .nb-secret-masked { letter-spacing: 0.05em; }
</style>

<!-- ============================================================== Daemon -->
<div class="nb-card">
    <h3>Daemon</h3>
    <?php if ($running): ?>
        <span class="nb-ok">Running</span>
    <?php else: ?>
        <span class="nb-bad">Stopped</span>
    <?php endif; ?>
    <?php if ($status && !empty($status['profileName'])): ?>
        &middot; profile <code class="nb-mono"><?=htmlspecialchars($status['profileName'])?></code>
    <?php endif; ?>
    <?php if ($status && !empty($status['daemonVersion'])): ?>
        &middot; <span class="nb-muted">v<?=htmlspecialchars($status['daemonVersion'])?></span>
    <?php endif; ?>

    <?php
        // Button enabled-state logic:
        //   daemon stopped       → only Restart usable (Connect/Disconnect disabled).
        //   daemon up, Connected → Connect disabled, Disconnect usable.
        //   daemon up, other     → Connect usable,  Disconnect disabled.
        $daemonState = $status['daemonStatus'] ?? '';
        $isConnected = $running && $daemonState === 'Connected';
        $canConnect    = $running && !$isConnected;
        $canDisconnect = $running &&  $isConnected;
        $disConnect    = $canConnect    ? '' : 'disabled';
        $disDisconnect = $canDisconnect ? '' : 'disabled';
    ?>
    <div class="nb-actions" style="margin-top:10px;">
        <input type="button" value="Connect"    onclick="nbAction('up')"      <?=$disConnect?>>
        <input type="button" value="Disconnect" onclick="nbAction('down')"    <?=$disDisconnect?>>
        <input type="button" value="Restart"    onclick="nbAction('restart')">
        <input type="button" value="Refresh"    onclick="location.reload()">
    </div>
</div>

<?php if ($status && isset($status['daemonStatus'])): ?>

    <!-- ====================================================== Connection -->
    <div class="nb-card">
        <h3>Connection</h3>
        <div class="nb-grid">
            <div>Daemon status</div>     <div><?=htmlspecialchars((string) $status['daemonStatus'])?></div>
            <div>NetBird IPv4</div>      <div><code class="nb-mono"><?=htmlspecialchars($status['netbirdIp'] ?? '-')?></code></div>
            <?php if (!empty($status['netbirdIpv6'])): ?>
                <div>NetBird IPv6</div>  <div><code class="nb-mono"><?=htmlspecialchars($status['netbirdIpv6'])?></code></div>
            <?php endif; ?>
            <div>FQDN</div>              <div><?=htmlspecialchars($status['fqdn'] ?? '-')?></div>
            <div>Public key</div>
            <div>
                <?php $pk = $status['publicKey'] ?? ''; ?>
                <?php if ($pk): ?>
                    <code class="nb-mono nb-secret-masked" id="nb-pubkey" data-value="<?=htmlspecialchars($pk)?>">••••••••••••••••••••••••••••••••</code>
                    <span class="nb-reveal" id="nb-pubkey-toggle" title="Show / hide public key" onclick="nbToggleSecret('nb-pubkey','nb-pubkey-toggle')">
                        <i class="fa fa-eye"></i>
                    </span>
                    <span class="nb-reveal" title="Copy public key" onclick="nbCopy(this.previousElementSibling.previousElementSibling)">
                        <i class="fa fa-clipboard"></i>
                    </span>
                <?php else: ?>
                    <code class="nb-mono">-</code>
                <?php endif; ?>
            </div>
            <div>Management</div>
            <div>
                <span class="<?=!empty($status['management']['connected']) ? 'nb-ok' : 'nb-bad'?>">
                    <?=!empty($status['management']['connected']) ? 'Connected' : 'Disconnected'?>
                </span>
                <?php if (!empty($status['management']['url'])): ?>
                    &middot; <code class="nb-mono"><?=htmlspecialchars($status['management']['url'])?></code>
                <?php endif; ?>
                <?php if (!empty($status['management']['error'])): ?>
                    <div class="nb-bad"><?=htmlspecialchars($status['management']['error'])?></div>
                <?php endif; ?>
            </div>
            <div>Signal</div>
            <div>
                <span class="<?=!empty($status['signal']['connected']) ? 'nb-ok' : 'nb-bad'?>">
                    <?=!empty($status['signal']['connected']) ? 'Connected' : 'Disconnected'?>
                </span>
                <?php if (!empty($status['signal']['url'])): ?>
                    &middot; <code class="nb-mono"><?=htmlspecialchars($status['signal']['url'])?></code>
                <?php endif; ?>
                <?php if (!empty($status['signal']['error'])): ?>
                    <div class="nb-bad"><?=htmlspecialchars($status['signal']['error'])?></div>
                <?php endif; ?>
            </div>
            <div>WireGuard interface</div>
            <div><?=!empty($status['usesKernelInterface']) ? 'Kernel module' : 'Userspace (wireguard-go)'?></div>
            <?php if ($pqInEffect !== 'off' || $pqLocal !== 'off'): ?>
                <div>Post-quantum</div>
                <div>
                    <span class="<?=$pqStalled ? 'nb-bad' : ($pqInEffect === 'off' ? 'nb-muted' : 'nb-ok')?>">
                        <?=htmlspecialchars(Netbird\pqModeLabel($pqInEffect))?>
                    </span>
                    <?php if ($pqInEffect !== 'off' && $pqConnected > 0): ?>
                        <span class="nb-muted">&middot; <?=$pqProtected?> of <?=$pqConnected?> connected peer<?=$pqConnected === 1 ? '' : 's'?> protected</span>
                    <?php endif; ?>
                    <?php if ($pqRaise !== ''): ?>
                        <?php $pqSaved = htmlspecialchars(Netbird\pqModeLabel($pqLocal)); ?>
                        <div class="nb-muted" style="font-size:0.9em;">
                            <?php if ($pqRaise === 'account'): ?>
                                Required by your NetBird account's minimum ML-KEM mode. This host's own setting is <?=$pqSaved?>.
                            <?php elseif ($pqRaise === 'unapplied'): ?>
                                This host's saved setting is <?=$pqSaved?>, which hasn't taken effect yet. Disconnect,
                                then Connect to apply it.
                            <?php else: ?>
                                Stricter than this host's saved setting (<?=$pqSaved?>). Either your NetBird account's
                                minimum ML-KEM mode requires it, or the saved setting hasn't taken effect yet;
                                Disconnect, then Connect to rule out the second.
                            <?php endif; ?>
                            <?php if (str_starts_with($pqLocal, 'rosenpass-')): ?>
                                Rosenpass is inactive while ML-KEM runs.
                            <?php endif; ?>
                        </div>
                    <?php endif; ?>
                    <?php if ($pqUnsupported): ?>
                        <div class="nb-warn" style="font-size:0.9em;">
                            ML-KEM is selected on the Settings tab, but the installed NetBird does not support
                            it, so this host connects without post-quantum protection.
                        </div>
                    <?php endif; ?>
                    <?php if ($pqStalled): ?>
                        <?php $pqName = str_starts_with($pqInEffect, 'mlkem-') ? 'ML-KEM' : 'Rosenpass'; ?>
                        <div class="nb-bad" style="font-size:0.9em;">
                            <?=$pqConnected?> peer<?=$pqConnected === 1 ? '' : 's'?> report as connected but
                            none has completed a WireGuard handshake, so this host is carrying no peer
                            traffic. Strict <?=$pqName?> refuses peers that don't run it, and NetBird still
                            shows them as "Connected".
                            <?php if ($pqName === 'Rosenpass'): ?>
                                Set Post-Quantum Protection to <b>Rosenpass (permissive)</b> or <b>Off</b> on
                                the Settings tab, or enable Rosenpass on the other peers.
                            <?php elseif ($pqRaise === 'account'): ?>
                                Lower the account's minimum ML-KEM mode, or enable ML-KEM on the other peers.
                            <?php else: ?>
                                <?php if ($pqRaise === ''): ?>
                                    Set Post-Quantum Protection to <b>ML-KEM (permissive)</b> or <b>Off</b> on the
                                    Settings tab, or enable ML-KEM on the other peers.
                                <?php else: ?>
                                    Disconnect, then Connect to apply the saved setting, or enable ML-KEM on the
                                    other peers.
                                <?php endif; ?>
                                If your NetBird account requires strict ML-KEM, lower its minimum ML-KEM mode
                                instead.
                            <?php endif; ?>
                        </div>
                    <?php endif; ?>
                </div>
            <?php endif; ?>
            <?php if (isset($status['lazyConnectionEnabled']) && $status['lazyConnectionEnabled']): ?>
                <div>Lazy connections</div><div>Enabled</div>
            <?php endif; ?>
            <?php if (!empty($status['forwardingRules'])): ?>
                <div>Forwarding rules</div><div><?=(int) $status['forwardingRules']?></div>
            <?php endif; ?>
        </div>
    </div>

    <!-- ========================================================= Networks -->
    <?php if (!empty($status['networks'])): ?>
        <div class="nb-card">
            <h3>Advertised networks</h3>
            <?php foreach ($status['networks'] as $net): ?>
                <span class="nb-pill"><code class="nb-mono"><?=htmlspecialchars($net)?></code></span>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>

    <!-- ====================================================== DNS Servers -->
    <?php
        // Always render this card (not just when nameserver groups exist), so a
        // host whose internet DNS broke after connecting can see why — the live
        // resolv.conf and whether NetBird is managing it. See issue #2.
        $dnsGroups = $status['dnsServers'] ?? [];
    ?>
        <div class="nb-card">
            <h3>DNS</h3>
            <div class="nb-grid">
                <div>NetBird DNS management</div>
                <div>
                    <span class="<?=$manageDns ? 'nb-ok' : 'nb-muted'?>">
                        <?=$manageDns ? 'Enabled' : 'Disabled (--disable-dns)'?>
                    </span>
                </div>
                <div>Host resolver (<code class="nb-mono">/etc/resolv.conf</code>)</div>
                <div>
                    <?php if ($resolvNs): ?>
                        <?php foreach ($resolvNs as $s): ?>
                            <code class="nb-mono"><?=htmlspecialchars($s)?></code><br>
                        <?php endforeach; ?>
                    <?php else: ?>
                        <span class="nb-muted">(none found)</span>
                    <?php endif; ?>
                    <div class="nb-muted" style="font-size:0.9em;">NetBird applies DNS changes a few seconds after connecting — may take a moment to reflect a toggle.</div>
                </div>
            </div>
            <?php if ($manageDns && !$dnsGroups): ?>
                <p class="nb-muted" style="margin:8px 0 0;">
                    NetBird is managing DNS but your network defines no nameserver groups, so
                    its resolver may not forward ordinary internet lookups. If names stop
                    resolving, add a nameserver group in the NetBird dashboard, or set
                    <b>Manage DNS</b> to <b>No</b> in Settings. See
                    <a href="https://github.com/netbirdio/netbird-unraid/issues/2" target="_blank" rel="noopener noreferrer">issue #2</a>.
                </p>
            <?php endif; ?>
            <?php if ($dnsGroups): ?>
            <table class="nb-table">
                <tr><th>Servers</th><th>Domains</th><th>State</th></tr>
                <?php foreach ($dnsGroups as $ns): ?>
                    <tr>
                        <td>
                            <?php foreach (($ns['servers'] ?? []) as $s): ?>
                                <code class="nb-mono"><?=htmlspecialchars($s)?></code><br>
                            <?php endforeach; ?>
                        </td>
                        <td>
                            <?php foreach (($ns['domains'] ?? []) as $d): ?>
                                <span class="nb-pill"><?=htmlspecialchars($d)?></span>
                            <?php endforeach; ?>
                            <?php if (empty($ns['domains'])): ?><span class="nb-muted">(any)</span><?php endif; ?>
                        </td>
                        <td>
                            <span class="<?=!empty($ns['enabled']) ? 'nb-ok' : 'nb-muted'?>">
                                <?=!empty($ns['enabled']) ? 'Enabled' : 'Disabled'?>
                            </span>
                            <?php if (!empty($ns['error'])): ?>
                                <div class="nb-bad"><?=htmlspecialchars($ns['error'])?></div>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </table>
            <?php endif; ?>
        </div>

    <!-- =========================================================== Relays -->
    <?php if (!empty($status['relays']['details'])): ?>
        <div class="nb-card">
            <h3>Relays (<?=(int) ($status['relays']['available'] ?? 0)?>/<?=(int) ($status['relays']['total'] ?? 0)?> available)</h3>
            <table class="nb-table">
                <tr><th>URI</th><th>State</th></tr>
                <?php foreach ($status['relays']['details'] as $r): ?>
                    <tr>
                        <td><code class="nb-mono"><?=htmlspecialchars($r['uri'] ?? '')?></code></td>
                        <td>
                            <span class="<?=!empty($r['available']) ? 'nb-ok' : 'nb-bad'?>">
                                <?=!empty($r['available']) ? 'Available' : 'Unavailable'?>
                            </span>
                            <?php if (!empty($r['error'])): ?>
                                <div class="nb-bad"><?=htmlspecialchars($r['error'])?></div>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </table>
        </div>
    <?php endif; ?>

    <!-- ============================================================ Peers -->
    <?php
    $peers = $status['peers']['details'] ?? [];
    $peerTotal     = (int) ($status['peers']['total']     ?? count($peers));
    $peerConnected = (int) ($status['peers']['connected'] ?? 0);
    ?>
    <div class="nb-card">
        <h3>Peers (<?=$peerConnected?>/<?=$peerTotal?> connected)</h3>
        <?php if (!$peers): ?>
            <p class="nb-muted">No peers reported by the daemon yet.</p>
        <?php else: ?>
            <table class="nb-table">
                <tr>
                    <th>FQDN / hostname</th>
                    <th>NetBird IP</th>
                    <th>Status</th>
                    <th>Connection</th>
                    <th>Latency</th>
                    <th>Last handshake</th>
                    <th>Transfer (RX / TX)</th>
                    <th>Networks</th>
                </tr>
                <?php foreach ($peers as $peer):
                    $conn = $peer['status'] ?? '';
                    $connClass = $conn === 'Connected' ? 'nb-ok' : ($conn === 'Connecting' ? 'nb-warn' : 'nb-bad');
                ?>
                    <tr>
                        <td><?=htmlspecialchars($peer['fqdn'] ?? '-')?></td>
                        <td>
                            <code class="nb-mono"><?=htmlspecialchars($peer['netbirdIp'] ?? '-')?></code>
                            <?php if (!empty($peer['netbirdIpv6'])): ?>
                                <br><code class="nb-mono nb-muted"><?=htmlspecialchars($peer['netbirdIpv6'])?></code>
                            <?php endif; ?>
                        </td>
                        <td><span class="<?=$connClass?>"><?=htmlspecialchars($conn ?: '-')?></span></td>
                        <td>
                            <?=htmlspecialchars($peer['connectionType'] ?? '-')?>
                            <?php
                                $ice = $peer['iceCandidateType'] ?? null;
                                if (is_array($ice) && (!empty($ice['local']) || !empty($ice['remote']))):
                            ?>
                                <div class="nb-muted" style="font-size:0.9em;">
                                    <?=htmlspecialchars(($ice['local'] ?? '?') . ' ⇄ ' . ($ice['remote'] ?? '?'))?>
                                </div>
                            <?php endif; ?>
                            <?php if (!empty($peer['relayAddress'])): ?>
                                <div class="nb-muted" style="font-size:0.85em;">
                                    via <code class="nb-mono"><?=htmlspecialchars($peer['relayAddress'])?></code>
                                </div>
                            <?php endif; ?>
                        </td>
                        <td><?=htmlspecialchars(Netbird\formatLatency($peer['latency'] ?? 0))?></td>
                        <td><?=htmlspecialchars(Netbird\relativeTime($peer['lastWireguardHandshake'] ?? null))?></td>
                        <td>
                            <span class="nb-muted">↓</span> <?=htmlspecialchars(Netbird\humanBytes((int) ($peer['transferReceived'] ?? 0)))?>
                            <br>
                            <span class="nb-muted">↑</span> <?=htmlspecialchars(Netbird\humanBytes((int) ($peer['transferSent']    ?? 0)))?>
                        </td>
                        <td>
                            <?php foreach (($peer['networks'] ?? []) as $net): ?>
                                <span class="nb-pill"><code class="nb-mono"><?=htmlspecialchars($net)?></code></span>
                            <?php endforeach; ?>
                            <?php if (empty($peer['networks'])): ?><span class="nb-muted">-</span><?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </table>
        <?php endif; ?>
    </div>

<?php else: ?>
    <div class="nb-card">
        <h3>Status output</h3>
        <pre><?=htmlspecialchars($rawStatus ?: '(daemon not responding)')?></pre>
        <?php if (!$running): ?>
            <p>The NetBird daemon isn't running. Click <b>Connect</b> or check the Settings tab.</p>
        <?php endif; ?>
    </div>
<?php endif; ?>

<script>
// Pull CSRF token straight from var.ini at render time so we don't depend
// on any global JS variable being set by the page chrome.
var nbCsrfToken = <?= json_encode((@parse_ini_file('/var/local/emhttp/var.ini') ?: [])['csrf_token'] ?? '') ?>;

function nbAction(action) {
    // Resolve the token in this order so we surface clearly what's happening:
    //  1. nbCsrfToken (the literal we render into the page from var.ini)
    //  2. window.csrf_token (if the page chrome sets one)
    //  3. read it out of a hidden input on the page (a few Unraid pages set one)
    var token = (typeof nbCsrfToken !== 'undefined' && nbCsrfToken)
             || (typeof csrf_token !== 'undefined' && csrf_token)
             || ($('input[name=csrf_token]').val() || '')
             || '';
    console.log('[netbird] nbAction', action, 'token len=', token.length, 'src=',
        (typeof nbCsrfToken !== 'undefined' && nbCsrfToken) ? 'nbCsrfToken'
      : (typeof csrf_token !== 'undefined' && csrf_token)   ? 'csrf_token'
      : ($('input[name=csrf_token]').val())                 ? 'dom-input' : 'none');

    $.post('/plugins/netbird/include/action.php', { action: action, csrf_token: token }, function(data) {
        var isError = data && (data.type === 'error' || data.type === 'warning');
        if (data && data.message) {
            swal({ title: data.title || 'NetBird', text: data.message, type: data.type || 'info' });
        }
        // Only refresh on success; on an error/warning leave the message up so the
        // user can read it and dismiss it themselves (nothing changed to refresh).
        if (!isError) {
            setTimeout(function(){ location.reload(); }, 1500);
        }
    }, 'json').fail(function(xhr){
        swal({ title: 'NetBird error', text: xhr.responseText || 'Request failed', type: 'error' });
    });
}

function nbToggleSecret(codeId, toggleId) {
    var code = document.getElementById(codeId);
    var tog  = document.getElementById(toggleId);
    var icon = tog ? tog.querySelector('i') : null;
    if (!code) return;
    var revealed = code.dataset.revealed === '1';
    if (revealed) {
        code.textContent = '••••••••••••••••••••••••••••••••';
        code.classList.add('nb-secret-masked');
        code.dataset.revealed = '0';
        if (icon) { icon.classList.remove('fa-eye-slash'); icon.classList.add('fa-eye'); }
    } else {
        code.textContent = code.dataset.value || '';
        code.classList.remove('nb-secret-masked');
        code.dataset.revealed = '1';
        if (icon) { icon.classList.remove('fa-eye'); icon.classList.add('fa-eye-slash'); }
    }
}

function nbCopy(el) {
    if (!el) return;
    var text = el.dataset.value || el.textContent;
    if (!text) return;
    if (navigator.clipboard && navigator.clipboard.writeText) {
        navigator.clipboard.writeText(text);
    } else {
        var ta = document.createElement('textarea');
        ta.value = text; document.body.appendChild(ta);
        ta.select(); document.execCommand('copy');
        document.body.removeChild(ta);
    }
}
</script>
<?php
} catch (\Throwable $e) {
    echo "<div style='background:#fee;padding:12px;border:1px solid #c00;border-radius:4px;'>"
       . "<b>NetBird plugin error</b><pre>" . htmlspecialchars($e->getMessage() . "\n@ " . $e->getFile() . ':' . $e->getLine()) . "</pre></div>";
}
?>
