import os
from microwakeword.audio.augmentation import Augmentation
from microwakeword.audio.clips import Clips
from microwakeword.audio.spectrograms import SpectrogramGeneration
from mmap_ninja.ragged import RaggedMmap
clips = Clips(input_directory="generated_samples", file_pattern="*.wav", max_clip_duration_s=None,
              remove_silence=False, random_split_seed=10, split_count=0.1)
augmenter = Augmentation(augmentation_duration_s=3.2, augmentation_probabilities={
    "SevenBandParametricEQ": 0.1, "TanhDistortion": 0.1, "PitchShift": 0.1, "BandStopFilter": 0.1,
    "AddColorNoise": 0.1, "AddBackgroundNoise": 0.75, "Gain": 1.0, "RIR": 0.5},
    impulse_paths=["mit_rirs"], background_paths=["fma_16k", "audioset_16k"],
    background_min_snr_db=-5, background_max_snr_db=10, min_jitter_s=0.195, max_jitter_s=0.205)
out = "generated_augmented_features"
for split in ["training", "validation", "testing"]:
    d = os.path.join(out, split); os.makedirs(d, exist_ok=True)
    name, rep, slide = "train", 2, 10
    if split == "validation": name, rep = "validation", 1
    if split == "testing": name, rep, slide = "test", 1, 1
    sp = SpectrogramGeneration(clips=clips, augmenter=augmenter, slide_frames=slide, step_ms=10)
    RaggedMmap.from_generator(out_dir=os.path.join(d, "wakeword_mmap"),
        sample_generator=sp.spectrogram_generator(split=name, repeat=rep), batch_size=100, verbose=True)
    print("split done", split, flush=True)
