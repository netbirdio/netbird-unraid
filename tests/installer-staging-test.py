"""Exercise the plugin's binary install block with all paths redirected to a sandbox."""

import io
import os
from pathlib import Path
import shutil
import stat
import subprocess
import tarfile
import tempfile
import unittest
import xml.etree.ElementTree as ET


ROOT = Path(__file__).resolve().parents[1]
BINARY = b"#!/bin/sh\necho netbird-test\n"


class InstallerStagingTest(unittest.TestCase):
    def setUp(self):
        self.temp = tempfile.TemporaryDirectory(prefix="netbird-install-test-")
        self.addCleanup(self.temp.cleanup)
        self.root = Path(self.temp.name)
        self.shared = self.root / "shared"
        self.sbin = self.root / "sbin"
        self.cache = self.root / "cache"
        self.tools = self.root / "tools"
        for directory in (self.shared, self.sbin, self.cache, self.tools):
            directory.mkdir()
        plugin = ET.parse(ROOT / "plugin/netbird.plg").getroot()
        self.install_script = plugin.find("./FILE[@Run='/bin/bash']/INLINE").text
        block = self.install_script.split("# Extract NetBird upstream binary into /usr/local/sbin\n", 1)[1]
        block = block.split("# Persist NetBird's identity on the USB flash", 1)[0]
        # Run the actual installer code, changing only its absolute destinations.
        self.block = (block.replace("/tmp/", str(self.shared) + "/")
                      .replace("/usr/local/sbin", str(self.sbin))
                      .replace("/boot/config/plugins/netbird/", str(self.cache) + "/"))
        archive = next(node.attrib["Name"] for node in plugin.findall("FILE")
                       if node.attrib.get("Name", "").endswith("_linux_amd64.tar.gz"))
        self.archive = self.cache / Path(archive).name
        self.target = self.sbin / "netbird"
        self.target.write_bytes(b"old binary")
        self.target.chmod(0o755)
        self.env = dict(os.environ, PATH=str(self.tools) + os.pathsep + os.environ["PATH"])
        self.continued = self.root / "continued"

        # Existing shared filenames, including a planted symlink, must survive.
        self.victim = self.root / "unrelated-file"
        self.victim.write_bytes(b"keep this file")
        (self.shared / "netbird").symlink_to(self.victim)
        for name in ("LICENSE", "README.md", "changelog.yml"):
            (self.shared / name).write_text("keep " + name)
        (self.shared / "LICENSES").mkdir()
        (self.shared / "LICENSES" / "keep.txt").write_text("keep licenses")
        self.shared_names = set(self.shared.iterdir())

    def make_archive(self, binary=True):
        entries = {"LICENSE": b"archive license", "README.md": b"archive readme",
                   "LICENSES/license.txt": b"archive license", "changelog.yml": b"archive changelog"}
        if binary:
            entries["netbird"] = BINARY
        with tarfile.open(self.archive, "w:gz") as archive:
            for name, data in entries.items():
                entry = tarfile.TarInfo(name)
                entry.size = len(data)
                entry.mode = 0o755 if name == "netbird" else 0o644
                archive.addfile(entry, io.BytesIO(data))

    def mock_command(self, name, body):
        command = self.tools / name
        command.write_text("#!/bin/sh\n" + body + "\n")
        command.chmod(0o755)

    def run_install(self, success):
        script = self.block + '\nprintf continued > "$NB_TEST_CONTINUED"\n'
        result = subprocess.run(["bash", "-c", script], capture_output=True, text=True,
                                timeout=10, env=dict(self.env, NB_TEST_CONTINUED=str(self.continued)))
        self.assertEqual(result.returncode == 0, success, result.stderr)
        self.assertEqual(self.continued.exists(), success)
        self.assertEqual(self.target.read_bytes(), BINARY if success else b"old binary")
        self.assertEqual(set(self.shared.iterdir()), self.shared_names, "staging directory leaked")
        self.assertTrue((self.shared / "netbird").is_symlink())
        self.assertEqual(self.victim.read_bytes(), b"keep this file")
        for name in ("LICENSE", "README.md", "changelog.yml"):
            self.assertEqual((self.shared / name).read_text(), "keep " + name)
        self.assertEqual((self.shared / "LICENSES" / "keep.txt").read_text(), "keep licenses")

    def test_success_uses_private_directory_and_installs_only_binary(self):
        self.make_archive()
        # Inspect the real staging directory before install copies the binary.
        self.mock_command("install", 'stage=$(dirname "$3")\n'
                          '[ "$(stat -c %a "$stage")" = 700 ] || exit 1\n'
                          '[ "$(ls -A "$stage")" = netbird ] || exit 1\n'
                          'exec ' + shutil.which("install") + ' "$@"')
        self.run_install(success=True)
        self.assertEqual(stat.S_IMODE(self.target.stat().st_mode), 0o755)

    def test_invalid_archive_stops_install_and_cleans_up(self):
        self.archive.write_bytes(b"not a tar archive")
        self.run_install(success=False)

    def test_missing_binary_stops_install_and_cleans_up(self):
        self.make_archive(binary=False)
        self.run_install(success=False)

    def test_failed_install_stops_and_cleans_up(self):
        self.make_archive()
        self.mock_command("install", "exit 1")
        self.run_install(success=False)

    def test_failed_mktemp_stops_install(self):
        self.make_archive()
        self.mock_command("mktemp", "exit 1")
        self.run_install(success=False)

    def test_termination_cleans_up(self):
        self.make_archive()
        self.mock_command("install", 'kill -TERM "$PPID"\nexit 1')
        self.run_install(success=False)

    def test_install_script_syntax(self):
        subprocess.run(["bash", "-n"], input=self.install_script, text=True, check=True)

    def run_nginx_watcher(self, addresses, listeners, apply=False):
        """Run the installer's or apply.sh's nginx watcher against fake ip, ss and rc.nginx."""
        if apply:
            source = (ROOT / "src/usr/local/emhttp/plugins/netbird/scripts/apply.sh").read_text()
            block = source.split("reload_nginx_when_wt0_ready() {\n", 1)[1].split("\n}\n", 1)[0]
        else:
            block = self.install_script.split("        # Reload nginx once wt0 has its address", 1)[1]
            block = block.split("        disown 2>/dev/null || true\n", 1)[0]
        reloads = self.root / "reloads"
        rc_nginx = self.tools / "rc.nginx"
        rc_nginx.write_text('#!/bin/sh\necho "$1" >> "%s"\n' % reloads)
        rc_nginx.chmod(0o755)
        # One line of `ip -4 -o addr show dev wt0` output per call; the last one repeats.
        calls = self.root / "ip-calls"
        answers = self.root / "ip-answers"
        answers.write_text("\n".join(addresses) + "\n")
        self.mock_command("ip", 'echo x >> "%s"\nn=$(($(wc -l < "%s")))\ntotal=$(($(wc -l < "%s")))\n'
                          '[ "$n" -le "$total" ] || n=$total\nsed -n "${n}p" "%s"' % (calls, calls, answers, answers))
        self.mock_command("ss", "cat <<'EOF'\n" + "\n".join(listeners) + "\nEOF")
        self.mock_command("sleep", "exit 0")
        script = "#" + block.replace("/etc/rc.d/rc.nginx", str(rc_nginx)) + "\nwait\n"
        subprocess.run(["bash", "-c", script], check=True, timeout=10, env=self.env)
        self.ip_calls = len(calls.read_text().split())
        return reloads.read_text().split() if reloads.exists() else []

    WT0 = "63: wt0    inet 100.64.0.9/16 brd 100.64.255.255 scope global wt0\\       valid_lft forever"
    NGINX_ON_WT0 = 'LISTEN 0 511 100.64.0.9:80 0.0.0.0:* users:(("nginx",pid=7574,fd=16))'
    NGINX_ON_LAN = 'LISTEN 0 511 192.168.1.5:80 0.0.0.0:* users:(("nginx",pid=7574,fd=15))'
    OTHERS_ON_WT0 = ['LISTEN 0 128 100.64.0.9:22 0.0.0.0:* users:(("sshd",pid=4682,fd=7))',
                     'LISTEN 0 4096 100.64.0.9:53 0.0.0.0:* users:(("netbird",pid=3534,fd=39))']

    def test_upgrade_does_not_reload_nginx_already_on_wt0(self):
        # Reloading here cuts the plugin window's output feed (issue #73).
        self.assertEqual(self.run_nginx_watcher([self.WT0], [self.NGINX_ON_LAN, self.NGINX_ON_WT0] + self.OTHERS_ON_WT0), [])

    def test_nginx_missing_from_wt0_is_reloaded_once(self):
        self.assertEqual(self.run_nginx_watcher([self.WT0], [self.NGINX_ON_LAN] + self.OTHERS_ON_WT0), ["reload"])

    def test_nginx_on_a_longer_address_does_not_count(self):
        longer = 'LISTEN 0 511 100.64.0.99:80 0.0.0.0:* users:(("nginx",pid=7574,fd=16))'
        self.assertEqual(self.run_nginx_watcher([self.WT0], [longer]), ["reload"])

    def test_watcher_waits_for_the_wt0_address(self):
        self.assertEqual(self.run_nginx_watcher(["", "", self.WT0], [self.NGINX_ON_LAN]), ["reload"])
        self.assertEqual(self.ip_calls, 3)

    def test_wt0_without_an_address_is_never_reloaded(self):
        self.assertEqual(self.run_nginx_watcher([""], [self.NGINX_ON_LAN]), [])
        self.assertEqual(self.ip_calls, 15)

    def test_apply_does_not_reload_nginx_already_on_wt0(self):
        listeners = [self.NGINX_ON_LAN, self.NGINX_ON_WT0] + self.OTHERS_ON_WT0
        self.assertEqual(self.run_nginx_watcher([self.WT0], listeners, apply=True), [])

    def test_apply_reloads_nginx_for_a_new_wt0(self):
        self.assertEqual(self.run_nginx_watcher([self.WT0], [self.NGINX_ON_LAN] + self.OTHERS_ON_WT0, apply=True), ["reload"])

    def test_apply_waits_for_the_wt0_address(self):
        self.assertEqual(self.run_nginx_watcher(["", "", self.WT0], [self.NGINX_ON_LAN], apply=True), ["reload"])
        self.assertEqual(self.ip_calls, 3)

    def add_wt0(self, before):
        """Run the installer's network-extra.cfg block on a sandbox file and return its bytes."""
        block = self.install_script.split("# Add wt0 to Unraid's nginx include list", 1)[1]
        block = block.split("# On upgrades or reinstalls with preserved settings", 1)[0]
        cfg = self.root / "network-extra.cfg"
        if before is not None:
            cfg.write_bytes(before)
        script = "#" + block.replace("/boot/config/network-extra.cfg", str(cfg))
        subprocess.run(["bash", "-c", script], check=True, timeout=10, capture_output=True)
        return cfg.read_bytes()

    def test_missing_network_extra_is_created(self):
        self.assertEqual(self.add_wt0(None), b'include_interfaces="wt0"\nexclude_interfaces=""\n')

    def test_other_lines_survive_when_include_is_missing(self):
        self.assertEqual(self.add_wt0(b'exclude_interfaces="eth1"\n'),
                         b'exclude_interfaces="eth1"\ninclude_interfaces="wt0"\n')

    def test_file_without_final_newline_keeps_its_last_line(self):
        self.assertEqual(self.add_wt0(b'exclude_interfaces="eth1"'),
                         b'exclude_interfaces="eth1"\ninclude_interfaces="wt0"\n')

    def test_wt0_joins_existing_interfaces(self):
        self.assertEqual(self.add_wt0(b'include_interfaces="br1 eth2"\nexclude_interfaces="eth1"\n'),
                         b'include_interfaces="br1 eth2 wt0"\nexclude_interfaces="eth1"\n')

    def test_empty_include_gets_only_wt0(self):
        self.assertEqual(self.add_wt0(b'include_interfaces=""\n'), b'include_interfaces="wt0"\n')

    def test_bare_assignment_is_handled(self):
        self.assertEqual(self.add_wt0(b'include_interfaces=br1\n'), b'include_interfaces="br1 wt0"\n')

    def test_crlf_file_is_handled(self):
        self.assertEqual(self.add_wt0(b'include_interfaces="br1"\r\nexclude_interfaces="eth1"\r\n'),
                         b'include_interfaces="br1 wt0"\nexclude_interfaces="eth1"\r\n')

    def test_listed_wt0_leaves_the_file_alone(self):
        before = b'include_interfaces="br1 wt0"\r\nexclude_interfaces="eth1"\r\n'
        self.assertEqual(self.add_wt0(before), before)

    def test_wt0_elsewhere_in_the_file_does_not_count(self):
        self.assertEqual(self.add_wt0(b'include_interfaces="wt00"\nexclude_interfaces="wt0"\n'),
                         b'include_interfaces="wt00 wt0"\nexclude_interfaces="wt0"\n')


if __name__ == "__main__":
    unittest.main()
