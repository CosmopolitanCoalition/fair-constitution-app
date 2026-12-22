"""Writes the manifest of a trained wake word model, in the form of wakewords/hey_jarvis.json.
Use: python write_manifest.py "<phrase>" <file name> <folder>"""
import json
import os
import sys

phrase, name, folder = sys.argv[1], sys.argv[2], sys.argv[3]
manifest = {
    "type": "micro",
    "wake_word": " ".join(w.capitalize() for w in phrase.split()),
    "author": "Trained on a Statecraft box with microWakeWord",
    "website": "https://github.com/kahrendt/microWakeWord",
    "model": name + ".tflite",
    "trained_languages": ["en"],
    "version": 2,
    # The loop replaces probability_cutoff with its own setting wake_cutoff.
    "micro": {"probability_cutoff": 0.97, "feature_step_size": 10, "sliding_window_size": 5,
              "tensor_arena_size": 30000, "minimum_esphome_version": "2024.7.0"},
}
with open(os.path.join(folder, name + ".json"), "w", encoding="utf-8") as f:
    json.dump(manifest, f, indent=2)
    f.write("\n")
print("manifest", os.path.join(folder, name + ".json"))
