"""python3 -m unittest scripts/ops/test_box_firewall.py

W-1112 - the host step of the page "What is open". No nft, no docker and no network: every program
answers from a table here. The rules themselves are tried on a real kernel by
tests/deploy/test_box_firewall_rules.sh, inside containers.
"""
import importlib.util
import json
import os
import subprocess
import tempfile
import unittest
from pathlib import Path

spec = importlib.util.spec_from_file_location("box_firewall", Path(__file__).with_name("box_firewall.py"))
bf = importlib.util.module_from_spec(spec)
spec.loader.exec_module(bf)

ALLOW = [{"proto": "tcp", "port": 8080, "reach": "mesh"}, {"proto": "tcp", "port": 443, "reach": "internet"},
         {"proto": "tcp", "port": 22, "reach": "home"}, {"proto": "udp", "port": 7882, "reach": "internet"},
         {"proto": "tcp", "port": 5432, "reach": "box"}]
NET = {"outside": ["eth0"], "inside4": ["172.18.0.0/16"], "inside6": [], "home6": ["2001:db8:1::/64"], "addresses": {}}


def plan(mode="closed", revision="r1", kept=None, allow=None):
    return {"mode": mode, "revision": revision, "kept": kept, "allow": ALLOW if allow is None else allow}


class Box:
    """A pretend box: it keeps the loaded table, and answers the programs the step asks."""

    def __init__(self):
        self.table = None
        self.refuse = False
        self.tool = True
        self.ss = ('tcp LISTEN 0 4096 0.0.0.0:8080 0.0.0.0:* users:(("docker-proxy",pid=9,fd=4))\n'
                   'tcp LISTEN 0 4096 [::]:8080 [::]:* users:(("docker-proxy",pid=8,fd=4))\n'
                   'tcp LISTEN 0 128 *:22 *:* users:(("sshd",pid=1,fd=3))\n'
                   'tcp LISTEN 0 4096 127.0.0.53%lo:53 0.0.0.0:* users:(("systemd-resolve",pid=2,fd=14))\n'
                   'tcp LISTEN 0 5 172.18.0.1:8765 0.0.0.0:* users:(("python3",pid=3,fd=3))\n'
                   'tcp LISTEN 0 5 0.0.0.0:9999 0.0.0.0:* users:(("odd program;",pid=4,fd=3))\n'
                   'udp UNCONN 0 0 0.0.0.0:40123 0.0.0.0:* users:(("cloudflared",pid=5,fd=3))\n')
        self.ps = "nginx\tfc_nginx\t0.0.0.0:8080->80/tcp, [::]:8080->80/tcp\npostgres\tfc_postgres\t127.0.0.1:5432->5432/tcp\n\tother\t0.0.0.0:7000-7002->7000-7002/tcp\nredis\tfc_redis\t6379/tcp\n"
        self.sets = {}

    def __call__(self, cmd, stdin=None, timeout=60):
        out, code = "", 0
        if cmd[0] == "ss":
            out = self.ss
        elif cmd[0] == "docker":
            out = self.ps
        elif cmd[:2] == ["nft", "--version"]:
            code = 0 if self.tool else 127
        elif cmd[:2] == ["nft", "-f"]:
            if self.refuse and "    drop\n" in stdin:
                code = 1
            else:
                self.table = stdin
        elif cmd[:3] == ["nft", "list", "table"]:
            code = 0 if self.table else 1
        elif cmd[:3] == ["nft", "delete", "table"]:
            self.table = None
        elif cmd[:2] == ["nft", "-j"]:
            out = json.dumps({"nftables": [{"set": {"elem": self.sets.get(cmd[-1], [])}}]})
        elif cmd[:1] == ["ip"] and "route" in cmd:
            out = json.dumps([{"dst": "default", "dev": "eth0"}] if "-4" in cmd else [])
        elif cmd[:1] == ["ip"]:
            out = json.dumps([
                {"ifname": "lo", "addr_info": [{"family": "inet", "local": "127.0.0.1", "prefixlen": 8}]},
                {"ifname": "eth0", "addr_info": [{"family": "inet", "local": "192.168.1.9", "prefixlen": 24}, {"family": "inet6", "local": "2600:1700:abcd:1::9", "prefixlen": 64}]},
                {"ifname": "br-abc", "addr_info": [{"family": "inet", "local": "172.18.0.1", "prefixlen": 16}]}])
        return subprocess.CompletedProcess(cmd, code, out, "")

    @property
    def closed(self):
        return self.table is not None and "    drop\n" in self.table


class Steps(unittest.TestCase):
    def setUp(self):
        self.dir = tempfile.TemporaryDirectory()
        self.addCleanup(self.dir.cleanup)
        self.shared = Path(self.dir.name) / "shared"
        self.shared.mkdir()
        self.box, self.now = Box(), 1000.0
        self.fw = self.start()

    def start(self):
        return bf.Firewall(self.box, self.shared, Path(self.dir.name) / "root" / "state.json", lambda: self.now, lambda: 5_000_000 + self.now)

    def write(self, **k):
        (self.shared / "plan.json").write_text(json.dumps(plan(**k)))

    def seen(self):
        return json.loads((self.shared / "seen.json").read_text())

    def test_it_starts_by_watching_and_blocks_nothing(self):
        self.fw.tick()
        self.assertFalse(self.box.closed)
        self.assertEqual(self.seen()["phase"], "watch")

    def test_a_close_that_nobody_keeps_goes_back_after_two_minutes(self):
        self.write(mode="watch", revision="r0")
        self.fw.tick()
        self.write()
        self.fw.tick()
        self.assertTrue(self.box.closed)
        self.assertEqual((self.seen()["phase"], self.seen()["until"]), ("trial", 5_000_000 + 1000 + 120))
        self.now += 119
        self.fw.tick()
        self.assertTrue(self.box.closed)
        self.now += 1
        self.fw.tick()
        self.assertFalse(self.box.closed)
        self.assertEqual((self.seen()["phase"], self.seen()["returned"], self.seen()["said"]), ("watch", "r1", "not_kept"))
        # The same choice is not tried again, also when the owner says keep too late.
        self.write(kept="r1")
        self.fw.tick()
        self.assertFalse(self.box.closed)

    def test_a_kept_close_holds_and_comes_back_after_a_start(self):
        self.write()
        self.fw.tick()
        self.now += 30
        self.write(kept="r1")
        self.fw.tick()
        self.assertEqual(self.seen()["phase"], "closed")
        self.now += 500
        self.fw.tick()
        self.assertTrue(self.box.closed)
        self.box.table = None
        again = self.start()
        again.tick()
        self.assertTrue(self.box.closed)

    def test_a_start_in_the_middle_of_a_trial_opens_the_box(self):
        self.write()
        self.fw.tick()
        self.assertTrue(self.box.closed)
        again = self.start()
        again.settle()
        self.assertFalse(self.box.closed)
        again.tick()
        self.assertFalse(self.box.closed)

    def test_a_wider_choice_on_a_closed_box_falls_back_to_the_closed_rules(self):
        self.write(kept=None)
        self.fw.tick()
        self.write(kept="r1")
        self.fw.tick()
        self.write(revision="r2", allow=[{"proto": "tcp", "port": 8080, "reach": "internet"}])
        self.fw.tick()
        self.assertNotIn("22", bf.ports(self.fw.current()["allow"], "tcp", "home"))
        self.now += 121
        self.fw.tick()
        self.assertTrue(self.box.closed)
        self.assertEqual(self.fw.current()["revision"], "r1")

    def test_watching_again_needs_no_word_and_holds_in_a_trial_too(self):
        for kept in (None, "r1"):
            with self.subTest(kept=kept):
                self.setUp()
                self.write()
                self.fw.tick()
                if kept:
                    self.write(kept=kept)
                    self.fw.tick()
                self.write(mode="watch", revision="r9")
                self.fw.tick()
                self.assertFalse(self.box.closed)
                self.now += 500
                self.fw.tick()
                self.assertFalse(self.box.closed)

    def test_a_kept_word_for_a_choice_this_box_never_tried_does_not_close_it(self):
        self.write(kept="r1")
        self.fw.tick()
        self.assertFalse(self.box.closed)
        self.assertEqual(self.seen()["said"], "ask_again")

    def test_rules_that_nft_refuses_leave_the_rules_before(self):
        self.box.refuse = True
        self.write()
        self.fw.tick()
        self.assertFalse(self.box.closed)
        self.assertEqual((self.seen()["said"], self.seen()["returned"]), ("refused", "r1"))

    def test_the_same_choice_with_a_new_port_of_a_setting_needs_no_second_word(self):
        self.write()
        self.fw.tick()
        self.write(kept="r1")
        self.fw.tick()
        self.write(kept="r1", allow=[{"proto": "tcp", "port": 8099, "reach": "home"}])
        self.fw.tick()
        self.assertTrue(self.box.closed)
        self.assertIn("8099", self.box.table)

    def test_rules_that_another_program_emptied_come_back(self):
        self.write()
        self.fw.tick()
        self.write(kept="r1")
        self.fw.tick()
        self.box.table = None
        self.now += bf.LOOK_SECONDS
        self.fw.tick()
        self.assertTrue(self.box.closed)

    def test_the_way_out_at_the_box(self):
        self.write()
        self.fw.tick()
        self.write(kept="r1")
        self.fw.tick()
        bf.open_now(self.fw)
        self.assertIsNone(self.box.table)
        again = self.start()
        again.tick()
        self.assertFalse(self.box.closed)

    def test_without_nft_it_still_tells_what_listens(self):
        self.box.tool = False
        self.write()
        self.fw.tick()
        self.assertEqual((self.seen()["phase"], self.seen()["tool"]), ("none", False))
        self.assertTrue(self.seen()["listeners"])

    def test_what_listens(self):
        self.box.sets = {"tried_outside_tcp": [{"elem": {"val": 9999, "expires": 5}}, 1234], "tried_home_tcp": [22]}
        self.fw.tick()
        rows = {(r["proto"], r["port"]): r for r in self.seen()["listeners"]}
        self.assertEqual((rows["tcp", 8080]["service"], rows["tcp", 8080]["bind"]), ("nginx", "net"))
        self.assertEqual((rows["tcp", 22]["program"], rows["tcp", 22]["bind"]), ("sshd", "net"))
        self.assertEqual(rows["tcp", 53]["bind"], "box")
        self.assertEqual(rows["tcp", 8765]["bind"], "box", "an address between the containers is inside the box")
        self.assertEqual(rows["tcp", 5432]["bind"], "box")
        self.assertEqual(rows["tcp", 9999]["program"], "oddprogram")
        self.assertEqual([rows["tcp", p]["service"] for p in (7000, 7001, 7002)], ["other"] * 3)
        self.assertNotIn(("tcp", 6379), rows)
        self.assertTrue(rows["udp", 40123]["short"])
        # Only a port that listens is told, so a scan of the box from outside does not fill the page.
        self.assertEqual(self.seen()["tried"], [{"proto": "tcp", "port": 22, "from": "home"}, {"proto": "tcp", "port": 9999, "from": "outside"}])

    def test_the_networks_of_the_box(self):
        net = bf.networks(self.box)
        self.assertEqual((net["outside"], net["inside4"], net["home6"]), (["eth0"], ["172.18.0.0/16"], ["2600:1700:abcd:1::/64"]))


class Plans(unittest.TestCase):
    def test_a_plan_of_another_shape_is_refused(self):
        good = plan()
        self.assertEqual(bf.checked_plan(good)["mode"], "closed")
        for bad in (None, [], good | {"mode": "off"}, good | {"revision": "a b"}, good | {"kept": 'x"; drop'}, good | {"allow": "all"},
                    good | {"allow": [{"proto": "tcp", "port": "22 }", "reach": "home"}]}, good | {"allow": [{"proto": "tcp", "port": True, "reach": "home"}]},
                    good | {"allow": [{"proto": "icmp", "port": 1, "reach": "home"}]}, good | {"allow": [{"proto": "tcp", "port": 70000, "reach": "home"}]},
                    good | {"allow": [{"proto": "tcp", "port": 22, "reach": "all"}]}):
            with self.assertRaises(ValueError, msg=repr(bad)[:80]):
                bf.checked_plan(bad)

    def test_a_close_that_leaves_no_page_is_refused(self):
        with self.assertRaises(ValueError):
            bf.checked_plan(plan(allow=[{"proto": "tcp", "port": 5432, "reach": "box"}]))

    def test_the_rules_open_each_port_to_its_reach_and_no_wider(self):
        text = bf.rules(bf.checked_plan(plan()), NET)
        self.assertIn("    tcp dport { 443 } accept", text)
        self.assertIn("    ip saddr @home4 tcp dport { 22, 8080 } accept", text)
        self.assertIn('    iifname { "tailscale0" } tcp dport { 443, 8080 } accept', text)
        self.assertIn('    iifname { "eth0" } ip daddr { 172.18.0.0/16 } drop', text)
        self.assertNotIn("5432", text)
        self.assertIn("priority -150", text, "before Docker sends the packet on")

    def test_watching_drops_nothing(self):
        self.assertNotIn("drop", bf.rules(bf.checked_plan(plan(mode="watch")), NET))


@unittest.skipUnless(os.name == "posix", "links and owner rights need Linux")
class SharedFolder(unittest.TestCase):
    def test_a_link_in_the_shared_folder_is_never_followed(self):
        with tempfile.TemporaryDirectory() as d:
            victim, shared = Path(d) / "victim", Path(d) / "shared"
            victim.write_text("keep")
            shared.mkdir()
            (shared / "seen.json").symlink_to(victim)
            bf.write_shared(shared, "seen.json", "{}")
            self.assertEqual(victim.read_text(), "keep")
            self.assertEqual((shared / "seen.json").read_text(), "{}")
            (Path(d) / "link").symlink_to(shared)
            with self.assertRaises(OSError):
                bf.write_shared(Path(d) / "link", "seen.json", "{}")


if __name__ == "__main__":
    unittest.main()
