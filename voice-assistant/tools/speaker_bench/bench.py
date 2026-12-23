"""The speaker bench (work row W-0976): compares speaker recognition methods on the processor of a small box.
Read README.md of this folder first. Three steps, each one resumes where it stopped:

  python bench.py fetch  --work DIR                 the models and the public voices (LibriSpeech test-clean)
  python bench.py embed  --work DIR --method NAME   the embeddings and the time and memory of one method
  python bench.py score  --work DIR                 the error rates of every method that has embeddings

  python bench.py embed  --work DIR --method NAME --samples FOLDER    the same on recordings of one household
  python bench.py score  --work DIR --samples FOLDER                  (FOLDER/<person>/*.wav, 16 kHz mono)

No audio leaves the box. The embeddings are kept in DIR until DIR is deleted.
"""
import argparse
import glob
import json
import os
import sys
import time
import urllib.request

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
import score as S  # noqa: E402

RATE = 16000
MODELS = "https://github.com/k2-fsa/sherpa-onnx/releases/download/speaker-recongition-models/"
METHODS = {
    # name: (kind, model file, size of the print)
    "resemblyzer": ("resemblyzer", None),                       # the method of the display today (speaker.py)
    "wespeaker-resnet34": ("onnx", "wespeaker_en_voxceleb_resnet34.onnx"),
    "campplus": ("onnx", "3dspeaker_speech_campplus_sv_en_voxceleb_16k.onnx"),
    "titanet-small": ("onnx", "nemo_en_titanet_small.onnx"),
}
VOICES = ["https://www.openslr.org/resources/12/test-clean.tar.gz", "https://us.openslr.org/resources/12/test-clean.tar.gz",
          "https://openslr.elda.org/resources/12/test-clean.tar.gz"]
ENROL_CLIPS, ENROL_S = 3, 4.0      # as the display enrols: three short phrases
CHECK_CLIPS = 10
CHECK_LENGTHS = (3.0, 1.5)         # one check: a short sentence, and a very short one ("yes, confirm")


def say(*a):
    print(time.strftime("%H:%M:%S"), *a, flush=True)


def download(urls, path):
    if os.path.exists(path) and os.path.getsize(path) > 0:
        return
    last = None
    for url in urls:
        try:
            say("download", url)
            urllib.request.urlretrieve(url, path + ".part")
            os.replace(path + ".part", path)
            return
        except Exception as e:  # the next address is tried
            last = e
    raise SystemExit("download failed: %s (%s)" % (os.path.basename(path), type(last).__name__))


def fetch(work):
    os.makedirs(os.path.join(work, "models"), exist_ok=True)
    for name, (kind, file) in METHODS.items():
        if file:
            download([MODELS + file], os.path.join(work, "models", file))
    if not os.path.isdir(os.path.join(work, "LibriSpeech", "test-clean")):
        tar = os.path.join(work, "test-clean.tar.gz")
        download(VOICES, tar)
        import tarfile
        with tarfile.open(tar) as t:
            t.extractall(work)
        os.remove(tar)
    say("fetch done")


def libri(work):
    """{speaker: {"sex": "F"|"M", "files": [flac, ...]}} of LibriSpeech test-clean."""
    root = os.path.join(work, "LibriSpeech")
    sex = {}
    with open(os.path.join(root, "SPEAKERS.TXT"), encoding="utf-8", errors="replace") as f:
        for line in f:
            p = [x.strip() for x in line.split("|")]
            if len(p) >= 3 and p[0].isdigit() and p[2] == "test-clean":
                sex[p[0]] = p[1]
    out = {}
    for sid in sorted(sex):
        files = sorted(glob.glob(os.path.join(root, "test-clean", sid, "*", "*.flac")))
        out[sid] = {"sex": sex[sid], "files": files}
    return out


def folder(samples):
    """{person: {"sex": "", "files": [wav, ...]}} of FOLDER/<person>/*.wav (recordings of one household)."""
    out = {}
    for d in sorted(os.listdir(samples)):
        files = sorted(glob.glob(os.path.join(samples, d, "*.wav")))
        if files:
            out[d] = {"sex": "", "files": files}
    return out


def read(path):
    import soundfile as sf
    wav, rate = sf.read(path, dtype="float32", always_2d=False)
    if getattr(wav, "ndim", 1) > 1:
        wav = wav.mean(axis=1)
    if rate != RATE:
        raise SystemExit("%s is %d Hz. The bench reads 16000 Hz." % (path, rate))
    return wav


def plan(corpus):
    """For each person: the enrolment clips and the check clips. Each clip is (file, seconds). A file is used once.
    A person with too few long files gets fewer checks."""
    import soundfile as sf
    out = {}
    for sid, c in corpus.items():
        long_enough = [f for f in c["files"] if sf.info(f).duration >= ENROL_S + 0.2]
        out[sid] = {"enrol": [(f, ENROL_S) for f in long_enough[:ENROL_CLIPS]],
                    "check": long_enough[ENROL_CLIPS:ENROL_CLIPS + CHECK_CLIPS]}
    return out


def cut(wav, seconds, skip=0.2):
    a = int(skip * RATE)
    return wav[a:a + int(seconds * RATE)]


def load(method, work, threads):
    kind, file = METHODS[method]
    if kind == "resemblyzer":
        import torch
        torch.set_num_threads(threads)
        # Seen on a Raspberry Pi 5 on 2026-12-23 (torch 2.16, aarch64): the model stops with "could not create a
        # primitive" in the oneDNN path. The plain path works.
        torch.backends.mkldnn.enabled = False
        from resemblyzer import VoiceEncoder, preprocess_wav
        # Seen on 2026-12-23 with torch 2.6 or newer: the weights file inside the resemblyzer package is in the old
        # format, and torch.load refuses it by default. The file is part of the installed package, so it is read
        # the old way for this one call.
        plain = torch.load
        torch.load = lambda *a, **k: plain(*a, **dict(k, weights_only=False))
        try:
            enc = VoiceEncoder("cpu", verbose=False)
        finally:
            torch.load = plain
        return lambda wav: [float(x) for x in enc.embed_utterance(preprocess_wav(wav, source_sr=RATE))]
    import sherpa_onnx
    cfg = sherpa_onnx.SpeakerEmbeddingExtractorConfig(model=os.path.join(work, "models", file), num_threads=threads, provider="cpu")
    ex = sherpa_onnx.SpeakerEmbeddingExtractor(cfg)

    def run(wav):
        st = ex.create_stream()
        st.accept_waveform(sample_rate=RATE, waveform=wav)
        st.input_finished()
        return [float(x) for x in ex.compute(st)]
    return run


def rss_mb():
    with open("/proc/self/status") as f:
        for line in f:
            if line.startswith("VmRSS:"):
                return int(line.split()[1]) / 1024.0
    return 0.0


def embed(work, method, threads, samples=None):
    tag = "household" if samples else "public"
    out_path = os.path.join(work, "emb-%s-%s.json" % (tag, method))
    if os.path.exists(out_path):
        say("embeddings of", method, "are there already")
        return
    import resource   # a box only: the score step also runs where this is absent
    corpus = folder(samples) if samples else libri(work)
    todo = plan(corpus)
    base = rss_mb()
    t0, c0 = time.time(), time.process_time()
    run = load(method, work, threads)
    run(read(next(iter(todo.values()))["enrol"][0][0])[:RATE * 2])   # the first use loads the rest of the model
    load_s, loaded = time.time() - t0, rss_mb()
    data = {"method": method, "threads": threads, "people": {}, "sex": {k: v["sex"] for k, v in corpus.items()}}
    wall = {str(n): [] for n in CHECK_LENGTHS}
    cpu = {str(n): [] for n in CHECK_LENGTHS}
    enrol_wall = []
    for i, (sid, p) in enumerate(todo.items()):
        t = time.time()
        enrol = [run(cut(read(f), s)) for f, s in p["enrol"]]
        enrol_wall.append(time.time() - t)
        checks = {str(n): [] for n in CHECK_LENGTHS}
        for f in p["check"]:
            wav = read(f)
            for n in CHECK_LENGTHS:
                clip = cut(wav, n)
                t, c = time.time(), time.process_time()
                checks[str(n)].append(run(clip))
                wall[str(n)].append(time.time() - t)
                cpu[str(n)].append(time.process_time() - c)
        data["people"][sid] = {"enrol": enrol, "checks": checks}
        say(method, "person %d of %d" % (i + 1, len(todo)))
    med = lambda xs: sorted(xs)[len(xs) // 2] if xs else 0.0
    p95 = lambda xs: sorted(xs)[int(len(xs) * 0.95)] if xs else 0.0
    data["perf"] = {
        "load_s": round(load_s, 2), "memory_before_mb": round(base), "memory_loaded_mb": round(loaded),
        "memory_peak_mb": round(resource.getrusage(resource.RUSAGE_SELF).ru_maxrss / 1024.0),
        "check_wall_s": {k: {"median": round(med(v), 3), "p95": round(p95(v), 3)} for k, v in wall.items()},
        "check_cpu_s": {k: {"median": round(med(v), 3)} for k, v in cpu.items()},
        "enrol_compute_s": {"median": round(med(enrol_wall), 3)}, "enrol_speech_s": ENROL_CLIPS * ENROL_S,
        "print_size": len(next(iter(data["people"].values()))["enrol"][0]),
        "load_average": open("/proc/loadavg").read().split()[:3], "total_s": round(time.time() - t0),
    }
    with open(out_path + ".part", "w") as f:
        json.dump(data, f)
    os.replace(out_path + ".part", out_path)
    say("embeddings of", method, "written", json.dumps(data["perf"]))


def score_one(data, margin):
    people = data["people"]
    prints = {sid: S.mean_print(p["enrol"]) for sid, p in people.items() if p["enrol"]}
    sex = data.get("sex") or {}
    known = {sid: sex.get(sid, "") for sid in prints}
    if any(known.values()):
        houses = S.households(known, 4)
    else:
        houses = [{"kind": "household", "members": sorted(prints)}]
    out = {}
    for length in sorted(next(iter(people.values()))["checks"]):
        checks = {sid: people[sid]["checks"][length] for sid in prints}
        rows = {}
        for kind in sorted({h["kind"] for h in houses}):
            tg, inh, outs = [], [], []
            hs = [h for h in houses if h["kind"] == kind]
            for n, h in enumerate(hs):
                rest = [s for s in sorted(prints) if s not in h["members"]]
                outsiders = rest[n % max(1, len(rest)):][:3] if rest else []
                a, b, c = S.trials(h["members"], prints, checks, outsiders)
                tg, inh, outs = tg + a, inh + b, outs + c
            imp = inh + outs
            e, et = S.eer(tg, imp)
            row = {"households": len(hs), "target_checks": len(tg), "in_house_impostor_scores": len(inh), "outside_impostor_scores": len(outs),
                   "eer": round(e, 4), "eer_threshold": round(et, 3), "at": {}}
            for name, cap in (("fa_1pct", 0.01), ("fa_0", 0.0)):
                t, fa, fr = S.threshold_for(tg, imp, cap)
                row["at"][name] = {"threshold": round(t, 3), "false_accept": round(fa, 4), "false_reject": round(fr, 4)}
            # The rule of the display at the threshold with no false accept seen: best member, ahead by the margin.
            t0 = row["at"]["fa_0"]["threshold"]
            tot = {}
            for n, h in enumerate(hs):
                rest = [s for s in sorted(prints) if s not in h["members"]]
                outsiders = rest[n % max(1, len(rest)):][:3] if rest else []
                for k, v in S.household_rule(h["members"], prints, checks, t0, margin, outsiders).items():
                    tot[k] = tot.get(k, 0) + v
            row["display_rule"] = dict(tot, threshold=t0, margin=margin)
            # The same rule at the limit the display uses today (config/display.php: speaker_strong 0.80).
            today = {}
            for n, h in enumerate(hs):
                rest = [s for s in sorted(prints) if s not in h["members"]]
                outsiders = rest[n % max(1, len(rest)):][:3] if rest else []
                for k, v in S.household_rule(h["members"], prints, checks, 0.80, margin, outsiders).items():
                    today[k] = today.get(k, 0) + v
            row["display_rule_today"] = dict(today, threshold=0.80, margin=margin)
            rows[kind] = row
        out[length] = rows
    return out


def score(work, samples=None, margin=0.08):
    tag = "household" if samples else "public"
    res = {}
    for path in sorted(glob.glob(os.path.join(work, "emb-%s-*.json" % tag))):
        with open(path) as f:
            data = json.load(f)
        res[data["method"]] = {"perf": data["perf"], "threads": data["threads"], "people": len(data["people"]), "rates": score_one(data, margin)}
    out = os.path.join(work, "results-%s.json" % tag)
    with open(out, "w") as f:
        json.dump(res, f, indent=1)
    for m, r in res.items():
        for length, rows in r["rates"].items():
            for kind, row in rows.items():
                a = row["at"]
                say("%-19s check %ss %-9s EER %.2f%%  at FA<=1%%: thr %.3f FR %.2f%%  at FA=0: thr %.3f FR %.2f%%" % (
                    m, length, kind, row["eer"] * 100, a["fa_1pct"]["threshold"], a["fa_1pct"]["false_reject"] * 100,
                    a["fa_0"]["threshold"], a["fa_0"]["false_reject"] * 100))
    say("results written:", out)


def main():
    ap = argparse.ArgumentParser()
    ap.add_argument("step", choices=["fetch", "embed", "score"])
    ap.add_argument("--work", required=True)
    ap.add_argument("--method", choices=sorted(METHODS))
    ap.add_argument("--threads", type=int, default=0, help="threads of one check; 0 takes the cores of the box less one")
    ap.add_argument("--samples", help="a folder of recordings of one household: FOLDER/<person>/*.wav")
    a = ap.parse_args()
    threads = a.threads or max(1, (os.cpu_count() or 2) - 1)
    if a.step == "fetch":
        fetch(a.work)
    elif a.step == "embed":
        embed(a.work, a.method or sys.exit("give --method"), threads, a.samples)
    else:
        score(a.work, a.samples)


if __name__ == "__main__":
    main()
