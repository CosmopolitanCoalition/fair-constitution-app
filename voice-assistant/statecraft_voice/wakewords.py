"""The wake words of this box (W-0743).

Two settings in settings.json (config.py) choose them:
  wake_model    the word of this box. The default is "computer" (order of 2026-12-20: the word, and no
                name for the assistant). Empty means none.
  wake_aliases  more wake words that also wake the box. The default keeps "hey_jarvis", the legacy name.

The word is a setting of the box. A person changes it on the node (Settings, Voice sounds): the box
tells the node which words it holds (shelf), the node answers with the word the person chose, and the
box writes it to its settings.json (choose, Sync). Only a word whose files are on the box is taken.

A name is looked up as <name>.json in the wakewords folder of the settings directory
(~/.config/statecraft-voice/wakewords), then in the wakewords folder of this program.
A full path to a .json file also works. The .json file names the model file beside it.
The older setting wake_words is still read: its names count as aliases.

Every word that loads wakes the box. A word whose file is missing, or that does not load, is
reported in one plain sentence. The loop keeps running with the words that loaded, and with no
word at all it keeps running too: the settings page says so. WAKE_WORD.md in the voice-assistant
folder says how to train a model for the name of a box.
"""
import json
import os
import re

from .config import CONF_DIR, DEFAULTS, SETTINGS_FILE, asset

# The name of a wake word model: the file name without ".json". Small letters, digits, "_" and "-".
NAME = re.compile(r"^[a-z0-9][a-z0-9_\-]{0,59}$")

# The most words a box tells the node it holds.
SHELF_MAX = 20


def names(cfg):
    """The wake words to load, in order: the box name model first, then the aliases. No name twice."""
    out = []
    model = str(cfg.get("wake_model") or "").strip()
    if model:
        out.append(model)
    aliases = cfg.get("wake_aliases")
    if not isinstance(aliases, list):
        aliases = list(DEFAULTS["wake_aliases"])
    legacy = cfg.get("wake_words")
    if isinstance(legacy, list) and legacy != DEFAULTS["wake_words"]:
        aliases = aliases + legacy
    for n in aliases:
        n = str(n or "").strip()
        if n and n not in out:
            out.append(n)
    return out


def find(name, conf_dir=None):
    """The .json file of one wake word, or None when no such file exists."""
    if name.endswith(".json") and os.path.isabs(name):
        return name if os.path.exists(name) else None
    for p in (os.path.join(conf_dir or CONF_DIR, "wakewords", name + ".json"), asset("wakewords", name + ".json")):
        if os.path.exists(p):
            return p
    return None


def spoken(name, config_path=None):
    """The words a person says for one wake word: the wake_word of its .json file, else the name."""
    if config_path:
        try:
            with open(config_path, encoding="utf-8") as f:
                w = json.load(f).get("wake_word")
            if isinstance(w, str) and w.strip():
                return w.strip()
        except (OSError, ValueError, AttributeError):
            pass
    base = os.path.basename(name)
    return (base[:-5] if base.endswith(".json") else base).replace("_", " ").strip().capitalize()


def shelf(conf_dir=None):
    """The words whose files are on this box: [{"name": file name, "word": the words a person says}].
    The folder of the settings directory first, then the folder of this program. No name twice."""
    out, seen = [], set()
    for folder in (os.path.join(conf_dir or CONF_DIR, "wakewords"), asset("wakewords")):
        try:
            files = sorted(os.listdir(folder))
        except OSError:
            continue
        for f in files:
            n = f[:-5]
            if not f.endswith(".json") or not NAME.match(n) or n in seen:
                continue
            seen.add(n)
            out.append({"name": n, "word": spoken(n, os.path.join(folder, f))})
    return out[:SHELF_MAX]


def choose(name, settings_file=None, conf_dir=None):
    """Writes the word of this box to settings.json. name is a file name from the shelf, or "" for no
    word of its own (the aliases still wake the box). True when the file changed. A name whose files
    are not on this box is not taken: the box never points at a word it cannot hear."""
    name = str(name or "").strip()
    if name and (not NAME.match(name) or find(name, conf_dir) is None):
        return False
    path = settings_file or SETTINGS_FILE
    try:
        with open(path, encoding="utf-8") as f:
            data = json.load(f)
        if not isinstance(data, dict):
            data = {}
    except (OSError, ValueError):
        data = {}
    if data.get("wake_model", DEFAULTS["wake_model"]) == name:
        return False
    data["wake_model"] = name
    os.makedirs(os.path.dirname(path) or ".", exist_ok=True)
    tmp = path + ".new"
    with open(tmp, "w", encoding="utf-8") as f:
        json.dump(data, f, indent=2)
    os.replace(tmp, path)   # one step: a stop never leaves half a settings file
    return True


class Sync:
    """Tells the node the words of this box and takes the word a person chose there.

    post(body) sends the body to the node and returns its answer (a dict). cfg() returns the newest
    settings. once(bank) sends the words that work, the word of the box and the shelf; when the
    answer names another word of the shelf, it is written to settings.json and once() returns True:
    the loop then loads its words again. A node that does not answer changes nothing."""

    def __init__(self, post, cfg, log=print, settings_file=None, conf_dir=None):
        self._post, self._cfg, self._log, self._file, self._conf = post, cfg, log, settings_file, conf_dir

    def body(self, bank):
        body = dict(bank.report)
        body["model"] = str(self._cfg().get("wake_model") or "").strip()
        body["available"] = shelf(self._conf)
        return body

    def once(self, bank):
        try:
            answer = self._post(self.body(bank))
        except Exception as e:
            self._log("wake words not reported: " + type(e).__name__)
            return False
        asked = answer.get("wake_model") if isinstance(answer, dict) else None
        if not isinstance(asked, str):
            return False
        if not choose(asked, self._file, self._conf):
            return False
        self._log("the word of this box is now " + (spoken(asked, find(asked, self._conf)) if asked else "not set") + ", as chosen on the node")
        return True


def problem(word, reason):
    """One plain sentence for a wake word that does not work."""
    if reason == "not_found":
        return "The wake word model for %s is missing, so add its files to the wakewords folder or remove it from the settings." % word
    return "The wake word model for %s did not load, so train it again or remove it from the settings." % word


class Bank:
    """The wake word models of this box. model_cls and features_cls are the classes of the
    wake word engine (pymicro_wakeword); tests give fakes. log(text) writes one log line."""

    def __init__(self, model_cls, features_cls, cfg, log=print, conf_dir=None):
        self._cls, self._feat, self._log, self._conf = model_cls, features_cls, log, conf_dir
        self.cfg = cfg
        self.last = ""
        self.models = {}
        self.report = {"active": [], "missing": []}
        self.reset()

    def reset(self):
        models, active, missing = {}, [], []
        for n in names(self.cfg):
            cp = find(n, self._conf)
            word = spoken(n, cp)
            if cp is None:
                missing.append({"name": word, "reason": "not_found"})
                self._log(problem(word, "not_found"))
                continue
            try:
                models[n] = self._cls.from_config(config_path=cp)
                active.append(word)
            except Exception as e:
                missing.append({"name": word, "reason": "not_loaded"})
                self._log(problem(word, "not_loaded") + " (" + type(e).__name__ + ")")
        if not models:
            self._log("No wake word works on this box, so add a wake word model. The loop keeps running.")
        self.models = models
        self.report = {"active": active, "missing": missing}
        self.feats = self._feat()

    def feed(self, chunk, cutoff):
        """True when a wake word was heard in this piece of sound. self.last names the word."""
        hit = False
        for x in self.feats.process_streaming(chunk):
            for n, m in self.models.items():
                m.probability_cutoff = cutoff
                if m.process_streaming(x):
                    hit, self.last = True, n
        return hit
