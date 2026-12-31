"""python tests/deploy/test_box_control.py

The helper of the box (scripts/ops/box_control.py): the first sound output and the router address.
No sound system, no network and no root: pactl and ip answer from a pretend box here. The sound cards
are the ones that were read on a real box with `pactl -f json list cards`.
"""
import contextlib
import copy
import importlib.util
import json
import os
import sys
import tempfile
import types
import unittest
from pathlib import Path
from unittest import mock

try:
    import pwd  # noqa: F401
except ImportError:  # a Windows PC has no account list; no test here reads it
    sys.modules["pwd"] = types.ModuleType("pwd")

HELPER = Path(__file__).resolve().parents[2] / "scripts" / "ops" / "box_control.py"
HDMI_CARD = "alsa_card.pci-0000_00_03.0"
MAIN_CARD = "alsa_card.pci-0000_00_1b.0"
TV = HDMI_CARD + "|hdmi-output-0"
SECOND = HDMI_CARD + "|hdmi-output-1"
SPEAKER = MAIN_CARD + "|analog-output-speaker"


def port(availability, priority, profiles):
    return {"description": "plug", "availability": availability, "priority": priority, "profiles": profiles}


CARDS = [
    {"name": HDMI_CARD, "active_profile": "off",
     "profiles": {"output:hdmi-stereo": {"priority": 5900}, "output:hdmi-stereo+input:mic": {"priority": 100}, "output:hdmi-stereo-extra1": {"priority": 5700}},
     "ports": {"hdmi-output-0": port("available", 5900, ["output:hdmi-stereo", "output:hdmi-stereo+input:mic"]),
               "hdmi-output-1": port("not available", 5800, ["output:hdmi-stereo-extra1"]),
               "hdmi-output-2": port("not available", 5700, ["output:hdmi-stereo-extra2"])}},
    {"name": MAIN_CARD, "active_profile": "output:analog-stereo",
     "profiles": {"output:analog-stereo": {"priority": 6500}},
     "ports": {"analog-output-lineout": port("not available", 9000, ["output:analog-stereo"]),
               "analog-output-speaker": port("availability unknown", 10000, ["output:analog-stereo"]),
               "analog-output-headphones": port("not available", 9900, ["output:analog-stereo"])}},
]
PLUGS = {"output:hdmi-stereo": ["hdmi-output-0"], "output:hdmi-stereo+input:mic": ["hdmi-output-0"], "output:hdmi-stereo-extra1": ["hdmi-output-1"],
         "output:analog-stereo": ["analog-output-lineout", "analog-output-speaker", "analog-output-headphones"]}


class Box:
    """A pretend box: it keeps the sound cards and the chosen output, and answers pactl and ip."""

    def __init__(self):
        self.cards = copy.deepcopy(CARDS)
        self.active = {MAIN_CARD: "analog-output-speaker"}
        self.default = "sink." + MAIN_CARD
        self.answers = True
        self.stuck = False
        self.changes = []
        self.services = []
        self.listens = False
        self.mic = "mic.usb"
        self.sources = [{"name": "out.monitor", "description": "Monitor"}, {"name": "mic.usb", "description": "USB mic"}]
        self.routes = "default via 192.168.1.1 dev eno1 proto dhcp src 192.168.1.20 metric 100\n"
        self.addr = "2: eno1    inet 192.168.1.20/24 brd 192.168.1.255 scope global dynamic eno1\n"

    def set_port(self, name, **values):
        card, plug = name.split("|")
        next(c for c in self.cards if c["name"] == card)["ports"][plug].update(values)

    def sinks(self):
        out = []
        for card in self.cards:
            plugs = PLUGS.get(card["active_profile"])
            if plugs:
                out.append({"name": "sink." + card["name"], "properties": {"device.name": card["name"]}, "mute": False,
                            "active_port": self.active.get(card["name"], plugs[0]), "ports": [{"name": p} for p in plugs],
                            "volume": {"front-left": {"value_percent": "50%"}}})
        return out

    def output(self):
        sink = next(s for s in self.sinks() if s["name"] == self.default)
        return sink["properties"]["device.name"] + "|" + sink["active_port"]

    def run(self, cmd, user=None, timeout=15, stdin=None):
        if cmd[0] == "ip":
            return self.routes if "route" in cmd else self.addr
        if cmd[0] == "systemctl":
            self.services.append(cmd[2:])
            if cmd[2] in ("restart", "disable"):
                self.listens = cmd[2] == "restart"
            return ("active" if self.listens else "inactive") + "\n" if cmd[2] == "is-active" else ""
        if cmd[0] != "pactl" or not self.answers:
            return None
        if cmd[1] == "-f":
            return json.dumps({"cards": self.cards, "sinks": self.sinks(), "sink-inputs": [], "sources": self.sources}[cmd[4]])
        if cmd[1] == "get-default-sink":
            return self.default + "\n"
        if cmd[1] == "get-default-source":
            return self.mic + "\n"
        self.changes.append(cmd[1:])
        if self.stuck:
            return ""
        if cmd[1] == "set-card-profile":
            next(c for c in self.cards if c["name"] == cmd[2])["active_profile"] = cmd[3]
        elif cmd[1] == "set-sink-port":
            self.active[cmd[2][len("sink."):]] = cmd[3]
        elif cmd[1] == "set-default-source":
            self.mic = cmd[2]
        elif cmd[1] == "set-default-sink":
            self.default = cmd[2]
        return ""


class BoxControlTest(unittest.TestCase):
    def setUp(self):
        tmp = tempfile.TemporaryDirectory()
        self.addCleanup(tmp.cleanup)
        self.dir = os.path.join(tmp.name, "box-control")
        self.state = os.path.join(tmp.name, "state")
        os.makedirs(self.dir)
        self.box = Box()
        self.start()

    def start(self):
        """Starts the helper again: a new program with the same folders."""
        spec = importlib.util.spec_from_file_location("box_control", HELPER)
        self.bc = importlib.util.module_from_spec(spec)
        spec.loader.exec_module(self.bc)
        self.bc.DIR, self.bc.STATE = self.dir, self.state
        self.bc.run = self.box.run
        self.bc.account = lambda: types.SimpleNamespace(pw_name="statecraft", pw_dir=self.state, pw_uid=1000, pw_gid=1000)

    def look(self):
        with mock.patch.object(self.bc.time, "sleep"):
            self.bc.look()
        return json.loads(Path(self.dir, "seen.json").read_text(encoding="utf-8"))

    def ask(self, number, **parts):
        Path(self.dir, "ask.json").write_text(json.dumps(dict(parts, id=number)), encoding="utf-8")

    def marker(self):
        file = Path(self.state, "sound-chosen")
        return file.read_text(encoding="utf-8") if file.exists() else None

    def test_voice_goes_on_with_a_key_of_its_own_and_off_keeps_the_key(self):
        self.assertFalse(self.look()["voice"]["available"], "no wake word program on this box")
        venv = os.path.join(self.state, "venv")
        os.makedirs(os.path.join(venv, "bin"))
        Path(venv, "bin", "python").write_text("", encoding="utf-8")
        self.bc.VOICE_VENV = venv
        self.bc.SCREEN_CONF = os.path.join(self.state, "kiosk.conf")
        Path(self.bc.SCREEN_CONF).write_text("KIOSK_USER=x\nNODE_URL=http://localhost:8090\n", encoding="utf-8")
        seen = self.look()["voice"]
        self.assertEqual((True, False, False, "USB mic", "Hey Jarvis"), (seen["available"], seen["on"], seen["has_key"], seen["mic"], seen["word"]))
        key = "cga_" + "a" * 40
        with mock.patch.object(self.bc.os, "chown", create=True):
            self.ask(1, voice={"on": True, "key": key, "key_id": "11111111-2222-4333-8444-555555555555"})
            seen = self.look()["voice"]
        self.assertEqual((True, True, "11111111-2222-4333-8444-555555555555"), (seen["on"], seen["has_key"], seen["key_id"]))
        conf = Path(self.state, ".config", "statecraft-voice")
        self.assertEqual(key + "\n", Path(conf, "api_key").read_text(encoding="utf-8"))
        said = json.loads(Path(conf, "settings.json").read_text(encoding="utf-8"))
        self.assertEqual({"mode": "satellite", "api_url": "http://localhost:8090/api/v1/assistant/voice"}, said)
        unit = Path(self.state, ".config", "systemd", "user", "statecraft-voice.service").read_text(encoding="utf-8")
        self.assertIn("ExecStart=" + os.path.join(venv, "bin", "python") + " -u -m statecraft_voice", unit)
        # The key is in no file of the app any more, and never in what the helper says.
        self.assertNotIn(key, Path(self.dir, "ask.json").read_text(encoding="utf-8") + Path(self.dir, "seen.json").read_text(encoding="utf-8"))
        # Off stops the program and keeps the key. On again needs no new key.
        with mock.patch.object(self.bc.os, "chown", create=True):
            self.ask(2, voice={"on": False})
            seen = self.look()["voice"]
            self.assertEqual((False, True), (seen["on"], seen["has_key"]))
            self.ask(3, voice={"on": True})
            self.assertTrue(self.look()["voice"]["on"])
        self.assertEqual(key + "\n", Path(conf, "api_key").read_text(encoding="utf-8"))

    def test_a_microphone_far_above_its_normal_level_goes_to_that_level_one_time(self):
        floors = {"mic.usb": [4300.0, 160.0], "mic.two": [90.0]}
        asked = []
        self.bc.mic_floor = lambda user, name: (asked.append(name), floors[name].pop(0) if floors[name] else None)[1]
        self.box.sources[1].update(volume={"mono": {"value": 65536}}, base_volume={"value": 20724})
        self.box.sources.append({"name": "mic.two", "volume": {"mono": {"value": 65536}}, "base_volume": {"value": 65536}})
        self.look()
        self.assertEqual([], asked, "a box that does not listen leaves its microphones alone")
        self.box.listens = True
        self.look()
        self.look()
        self.assertIn(["set-source-volume", "mic.usb", "20724"], self.box.changes)
        self.assertEqual((["mic.usb", "mic.usb"], "mic.usb"), (asked, self.box.mic))
        # Another microphone gives nothing: the one that gives sound takes its place.
        self.box.sources.append({"name": "mic.dead"})
        floors.update({"mic.dead": [None], "mic.usb": [160.0], "mic.two": [90.0]})
        self.box.mic = "mic.dead"
        self.look()
        self.assertEqual("mic.two", self.box.mic)
        self.look()
        self.assertEqual("mic.two", self.box.mic)

    def test_a_microphone_that_sends_only_silence_is_named_and_asked_again(self):
        floors = [None, None, 90.0]
        self.bc.mic_floor = lambda user, name: floors.pop(0)
        self.box.listens = True
        self.look()
        silent = os.path.join(self.state, "voice-mic-silent")
        self.assertEqual("mic.usb", Path(silent).read_text(encoding="utf-8"))
        self.look()
        self.assertEqual(2, len(floors), "it is not asked again at once")
        os.utime(silent, (1, 1))
        self.look()
        os.utime(silent, (1, 1))
        self.look()
        self.assertEqual(([], ""), (floors, Path(silent).read_text(encoding="utf-8")), "sound came, so the mark is gone")

    def test_the_hdmi_output_with_a_screen_is_chosen_one_time(self):
        seen = self.look()
        self.assertEqual(TV, self.box.output())
        self.assertEqual("auto", self.marker())
        self.assertEqual([TV], [s["name"] for s in seen["sound"]["sinks"] if s["default"]])
        # The profile with a microphone is kept.
        self.assertIn(["set-card-profile", HDMI_CARD, "output:hdmi-stereo+input:mic"], self.box.changes)
        self.box.changes.clear()
        self.look()
        self.assertEqual([], self.box.changes)

    def test_an_hdmi_output_that_is_not_available_or_unknown_is_not_chosen(self):
        for availability in ("not available", "availability unknown", "unknown", "", None):
            self.box.set_port(TV, availability=availability)
            self.look()
            self.assertEqual([], self.box.changes, availability)
            self.assertIsNone(self.marker())
        # The TV is switched on late.
        self.box.set_port(TV, availability="available")
        self.look()
        self.assertEqual(TV, self.box.output())
        self.assertEqual("auto", self.marker())

    def test_an_output_that_is_not_hdmi_is_never_chosen(self):
        self.box.set_port(TV, availability="not available")
        self.box.set_port(MAIN_CARD + "|analog-output-headphones", availability="available")
        self.look()
        self.assertEqual([], self.box.changes)
        self.assertIsNone(self.marker())

    def test_the_higher_priority_wins_between_two_screens(self):
        self.box.set_port(SECOND, availability="available")
        self.look()
        self.assertEqual(TV, self.box.output())

        self.box = Box()
        os.remove(os.path.join(self.state, "sound-chosen"))
        self.start()
        self.box.set_port(SECOND, availability="available", priority=6000)
        self.look()
        self.assertEqual(SECOND, self.box.output())

    def test_the_choice_of_a_person_stays(self):
        self.box.set_port(TV, availability="not available")
        self.look()
        self.ask(1, sound={"sink": SPEAKER})
        self.look()
        self.assertEqual("person", self.marker())
        self.box.set_port(TV, availability="available")
        self.box.changes.clear()
        self.look()
        self.start()
        self.look()
        self.assertEqual([], self.box.changes)
        self.assertEqual(SPEAKER, self.box.output())

    def test_a_person_changes_the_output_after_the_first_choice(self):
        self.look()
        self.ask(1, sound={"sink": SPEAKER})
        self.look()
        self.assertEqual("person", self.marker())
        self.look()
        self.assertEqual(SPEAKER, self.box.output())

    def test_a_restart_of_the_helper_keeps_the_marker(self):
        self.look()
        self.box.default = "sink." + MAIN_CARD
        self.box.changes.clear()
        self.start()
        self.look()
        self.assertEqual("auto", self.marker())
        self.assertEqual([], self.box.changes)

    def test_an_older_box_with_requests_keeps_its_output(self):
        os.makedirs(self.state)
        Path(self.state, "done").write_text("4", encoding="utf-8")
        self.look()
        self.assertEqual("person", self.marker())
        self.assertEqual([], self.box.changes)

    def test_a_request_that_names_no_output_does_not_stop_the_first_choice(self):
        self.box.set_port(TV, availability="not available")
        self.look()
        self.ask(1, remote_login={"on": False}, sound={"volume": 40})
        self.assertEqual(1, self.look()["done"])
        self.start()
        self.box.set_port(TV, availability="available")
        self.look()
        self.assertEqual(TV, self.box.output())
        self.assertEqual("auto", self.marker())

    def test_a_silent_sound_system_is_asked_again(self):
        self.box.answers = False
        self.assertFalse(self.look()["sound"]["available"])
        self.assertIsNone(self.marker())
        self.box.answers = True
        self.look()
        self.assertEqual(TV, self.box.output())

    def test_a_choice_that_did_not_work_is_not_recorded(self):
        self.box.stuck = True
        self.look()
        self.assertIsNone(self.marker())
        self.box.stuck = False
        self.look()
        self.assertEqual("auto", self.marker())

    def test_an_error_in_the_first_choice_does_not_stop_the_report(self):
        self.bc.sound_first = mock.Mock(side_effect=OSError("disk"))
        with contextlib.redirect_stderr(open(os.devnull, "w")) as quiet:
            self.assertEqual("192.168.1.1", self.look()["network"]["gateway"])
        quiet.close()

    def test_the_helper_rests_while_nobody_reads_and_nothing_is_asked(self):
        self.assertTrue(self.bc.waits(None, 1000.0), "the first look is a full one")
        self.look()
        self.assertFalse(self.bc.waits(1000.0, 1010.0))
        self.assertTrue(self.bc.waits(1000.0, 1000.0 + self.bc.REST))
        # A page reads the answer: the app touches this file.
        Path(self.dir, "wanted").touch()
        now = os.stat(os.path.join(self.dir, "wanted")).st_mtime
        self.assertTrue(self.bc.waits(now - 1, now + 5))
        self.assertFalse(self.bc.waits(now - 1, now + 60))
        # A new choice never waits.
        self.ask(1, sound={"volume": 10})
        self.assertTrue(self.bc.waits(now - 1, now + 60))
        self.look()
        self.assertFalse(self.bc.waits(now - 1, now + 60))
        # The app still learns that the helper runs.
        at = json.loads(Path(self.dir, "seen.json").read_text(encoding="utf-8"))["at"]
        self.assertTrue(self.bc.still_here(at + 30))
        self.assertEqual(at + 30, json.loads(Path(self.dir, "seen.json").read_text(encoding="utf-8"))["at"])

    def test_a_container_that_docker_does_not_know_is_ended_at_the_second_look(self):
        known, lost = "a" * 64, "b" * 64
        with tempfile.TemporaryDirectory() as scopes:
            for number in (known, lost):
                os.makedirs(os.path.join(scopes, "docker-%s.scope" % number))
            ended = lambda number: os.path.exists(os.path.join(scopes, "docker-%s.scope" % number, "cgroup.kill"))
            self.bc.SCOPES = scopes
            self.bc.run = lambda *a, **k: None
            self.bc.lost_parts()
            self.bc.lost_parts()
            self.assertFalse(ended(lost), "Docker did not answer")
            self.bc.run = lambda *a, **k: known + "\n"
            self.bc.lost_parts()
            self.assertFalse(ended(lost), "one look is not enough")
            self.bc.lost_parts()
            self.assertTrue(ended(lost))
            self.assertFalse(ended(known))

    def test_the_network_part_of_the_report(self):
        self.box.routes = ("default via 172.18.0.1 dev docker0\n"
                           "default via 172.19.0.1 dev br-1a2b3c4d5e6f\n"
                           "default via 172.20.0.1 dev veth12ab\n"
                           "default via 10.9.9.9 dev eno2 linkdown\n"
                           "default dev ppp0 scope link\n"
                           "default via inet6 fe80::1 dev eno1\n"
                           "default via 172.16.0.1 dev wlan0 proto dhcp src 172.16.0.40 metric 600\n"
                           "default via 192.168.7.1 dev eno3 metric 700\n")
        self.box.addr = ("2: eno3    inet 192.168.7.20/24 brd 192.168.7.255 scope global eno3\n"
                         "3: wlan0    inet 172.16.0.40/24 brd 172.16.0.255 scope global dynamic wlan0\n"
                         "4: docker0    inet 172.17.0.1/16 brd 172.17.255.255 scope global docker0\n"
                         "5: br-1a2b3c4d5e6f    inet 172.18.0.1/16 scope global br-1a2b3c4d5e6f\n")
        self.assertEqual({"addresses": ["172.16.0.40", "192.168.7.20"], "gateway": "172.16.0.1"}, self.look()["network"])
        self.box.routes = "default via 172.18.0.1 dev docker0\n"
        self.assertEqual({"addresses": ["192.168.7.20", "172.16.0.40"], "gateway": ""}, self.look()["network"])
        self.box.routes = self.box.addr = None
        self.assertEqual({"addresses": [], "gateway": ""}, self.look()["network"])


class VolumeKeys(unittest.TestCase):
    """The volume keys of a remote change the sound of the box (2026-12-31: a remote on a television did nothing)."""

    def setUp(self):
        spec = importlib.util.spec_from_file_location("box_control", HELPER)
        self.bc = importlib.util.module_from_spec(spec)
        spec.loader.exec_module(self.bc)

    def event(self, code, value, kind=1):
        return self.bc.KEY_EVENT.pack(0, 0, kind, code, value)

    def test_the_volume_line_of_the_player_sets_the_box_and_nothing_else_in_the_file_does(self):
        calls = []
        with tempfile.TemporaryDirectory() as d, mock.patch.object(self.bc, "DIR", d), mock.patch.object(self.bc, "pactl", lambda user, *a: calls.append(a)):
            self.assertTrue(self.bc.level_ask(None, {"volume": 130, "mute": False}))
            self.assertEqual(calls, [("set-sink-volume", "@DEFAULT_SINK@", "100%"), ("set-sink-mute", "@DEFAULT_SINK@", "0")])
            self.assertEqual(self.bc.read_json(os.path.join(d, "level.json"))["volume"], 100)
            for bad in (None, {}, {"volume": "50; reboot", "mute": False}, {"volume": True, "mute": False}, {"volume": 5}):
                self.assertFalse(self.bc.level_ask(None, bad))
            self.assertEqual(len(calls), 2)

    def test_a_power_key_of_a_remote_asks_and_one_press_gives_one_choice(self):
        self.assertEqual(self.bc.key_presses(self.event(116, 1) + self.event(116, 2) + self.event(116, 0)), [116])
        ran = []
        with tempfile.TemporaryDirectory() as d, mock.patch.object(self.bc, "DIR", d), mock.patch.object(self.bc, "run", ran.append), mock.patch.object(self.bc, "can_sleep", lambda: False):
            self.assertFalse(self.bc.power_ask({"do": "off"}), "no press, no choice")
            self.assertTrue(self.bc.power_press(0.0))
            for bad in (None, {}, [], {"do": "sleep"}, {"do": "rm"}):
                self.assertFalse(self.bc.power_ask(bad))
            self.assertTrue(self.bc.power_ask({"do": "restart"}))
            self.assertFalse(self.bc.power_ask({"do": "off"}))
            self.assertEqual(ran, [["systemctl", "reboot"]])
            self.assertFalse(self.bc.power_press(60.0), "the press that woke the box")
            self.bc.power_press(60.0)
            self.bc.POWER["pressed"] -= 200
            self.assertFalse(self.bc.power_ask({"do": "off"}))

    def test_the_corner_mutes_every_microphone_and_tells_the_state(self):
        mics = [{"name": "a", "description": "Table", "mute": False}, {"name": "b", "mute": False}, {"name": "tv.monitor", "mute": False}]

        def pactl(user, *args):
            for m in mics:
                if args[:2] == ("set-source-mute", m["name"]):
                    m["mute"] = args[2] == "1"
            return "a" if args[0] == "get-default-source" else ""

        with tempfile.TemporaryDirectory() as d, mock.patch.object(self.bc, "DIR", d), mock.patch.object(self.bc, "pactl", pactl), \
                mock.patch.object(self.bc, "pactl_json", lambda u, w: mics), mock.patch.object(self.bc, "gateway", lambda: ("", None)):
            for ask, muted in ((None, False), ({"mic_mute": "yes"}, False), ({"mic_mute": True}, True), ({}, True), ({"mic_mute": False}, False)):
                self.bc.corner_ask("user", ask)
                told = self.bc.read_json(os.path.join(d, "corner.json"))
                self.assertEqual(told["mic"], {"name": "Table", "muted": muted})
                self.assertEqual([m["mute"] for m in mics], [muted, muted, False])
            self.assertIsNone(told["network"]["kind"])

    def test_the_clock_takes_only_a_zone_that_the_box_knows(self):
        with tempfile.TemporaryDirectory() as d:
            os.makedirs(os.path.join(d, "Europe"))
            open(os.path.join(d, "Europe", "Rome"), "w").close()
            done = []
            with mock.patch.object(self.bc, "run", lambda c, **k: done.append(c)):
                for bad in (None, {}, {"zone": 5}, {"zone": "Europe/Nowhere"}, {"zone": "../Europe/Rome"}, {"zone": "Europe"}, {"zone": "--help"}):
                    self.assertFalse(self.bc.zone_ask(bad, d))
                self.assertTrue(self.bc.zone_ask({"zone": "Europe/Rome"}, d))
            self.assertEqual(done, [["timedatectl", "set-timezone", "Europe/Rome"]])

    def test_the_battery_of_a_remote_is_not_the_battery_of_the_box(self):
        with tempfile.TemporaryDirectory() as d:
            def supply(name, **files):
                os.makedirs(os.path.join(d, name))
                for part, text in files.items():
                    with open(os.path.join(d, name, part), "w", encoding="utf-8") as f:
                        f.write(text)
            supply("hid", type="Battery", scope="Device", capacity="50")
            self.assertIsNone(self.bc.corner_battery(d))
            supply("BAT0", type="Battery", capacity="80", status="Charging")
            self.assertEqual(self.bc.corner_battery(d), {"percent": 80, "charging": True})

    def test_the_button_on_the_box_is_not_heard_and_a_remote_is(self):
        with tempfile.TemporaryDirectory() as d:
            for name, bus, keys in (("event0", "0019", "10000000000000 0"), ("event1", "0003", "10000000000000 0"), ("event2", "0003", "1")):
                os.makedirs(os.path.join(d, name, "device", "capabilities"))
                os.makedirs(os.path.join(d, name, "device", "id"))
                for part, text in ((("capabilities", "key"), keys), (("id", "bustype"), bus)):
                    with open(os.path.join(d, name, "device", *part), "w", encoding="ascii") as f:
                        f.write(text)
            self.assertEqual(self.bc.key_devices(d), ["/dev/input/event1"])

    def test_only_a_press_of_a_volume_key_counts(self):
        data = self.event(115, 1) + self.event(0, 0, 0) + self.event(115, 0) + self.event(115, 2) + self.event(30, 1) + self.event(113, 2)
        self.assertEqual(self.bc.key_presses(data), [115, 115])

    def test_the_level_moves_stays_in_its_range_and_is_told_to_the_page(self):
        for start, codes, want, mute in ((40, [115, 115], 50, False), (98, [115], 100, False), (3, [114], 0, False), (40, [113], 40, True)):
            calls = []

            def pactl(user, *args):
                calls.append(args)
                return {"get-sink-volume": "Volume: front-left: 26214 /  %d%% / -23.88 dB" % start, "get-sink-mute": "Mute: no"}.get(args[0], "")

            with tempfile.TemporaryDirectory() as d, mock.patch.object(self.bc, "DIR", d), mock.patch.object(self.bc, "pactl", pactl):
                self.assertEqual(self.bc.volume_keys(None, codes), (want, mute))
                told = self.bc.read_json(os.path.join(d, "level.json"))
                self.assertEqual((told["volume"], told["mute"]), (want, mute))
            self.assertEqual(("set-sink-mute", "@DEFAULT_SINK@", "1") in calls, mute)


if __name__ == "__main__":
    unittest.main()
