import os, datasets, scipy.io.wavfile, numpy as np
os.makedirs("mit_rirs", exist_ok=True)
ds = datasets.load_dataset("davidscripka/MIT_environmental_impulse_responses", split="train", streaming=True)
n = 0
for row in ds:
    name = row["audio"]["path"].split("/")[-1]
    scipy.io.wavfile.write(os.path.join("mit_rirs", name), 16000, (row["audio"]["array"] * 32767).astype(np.int16))
    n += 1
print("rirs", n)
