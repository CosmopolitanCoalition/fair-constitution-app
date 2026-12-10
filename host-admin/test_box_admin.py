"""python host-admin/test_box_admin.py"""
import unittest

import box_admin as b


class ClassifyTest(unittest.TestCase):
    def test_never(self):
        for cmd in ["cat /srv/wos/app/.env", "cat ~/.ssh/id_ed25519", "printenv", "env | grep x", "sudo rm -rf /", "rm -rf ~",
                    "mkfs.ext4 /dev/sda", "sudo visudo", "sudo useradd x", "docker exec fc_postgres pg_dump x", "swaymsg seat - cursor press button1",
                    "cat ~/.config/statecraft-voice/api_key", "ls\nrm x", "x" * 301, ""]:
            self.assertEqual(b.classify(cmd)[0], "never", cmd)

    def test_individual(self):
        for cmd in ["sudo apt update", "docker ps", "rm file", "systemctl --user restart statecraft-voice", "echo x > y", "curl http://x", "git pull"]:
            self.assertEqual(b.classify(cmd)[0], "individual", cmd)

    def test_ordinary(self):
        for cmd in ["uptime", "df -h", "free -m", "ls /srv/wos/app", "journalctl --user -n 20"]:
            self.assertEqual(b.classify(cmd)[0], "ordinary", cmd)

    def test_scrub(self):
        self.assertNotIn("hunter2", b.scrub("password=hunter2"))

    def test_lab_limits(self):
        self.assertIsNone(b.lab_rel("host-admin/box_admin.py"))
        self.assertIsNone(b.lab_rel("../x.py"))
        self.assertIsNone(b.lab_rel("voice-assistant/../routes/web.php"))
        self.assertEqual(b.lab_rel("device-control/device_control.py"), "device-control/device_control.py")


if __name__ == "__main__":
    unittest.main()
