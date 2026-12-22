"""background sounds from one parquet part of the public AudioSet copy. Writes 16 kHz mono WAV files."""
import io, os, subprocess, sys
import pyarrow.parquet as pq
src, out, limit = sys.argv[1], sys.argv[2], int(sys.argv[3])
os.makedirs(out, exist_ok=True)
pf = pq.ParquetFile(src)
n = 0
for batch in pf.iter_batches(batch_size=16, columns=["audio"]):
    for item in batch.column("audio").to_pylist():
        data = item.get("bytes") if isinstance(item, dict) else None
        if not data:
            continue
        o = os.path.join(out, "as_%05d.wav" % n)
        if not os.path.exists(o):
            subprocess.run(["ffmpeg", "-nostdin", "-loglevel", "error", "-y", "-i", "pipe:0", "-ac", "1", "-ar", "16000", "-sample_fmt", "s16", o], input=data)
        n += 1
        if n >= limit:
            print("audioset wavs", n); sys.exit(0)
print("audioset wavs", n)
