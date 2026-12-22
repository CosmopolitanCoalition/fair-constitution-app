import yaml
c = {"window_step_ms": 10, "train_dir": "trained_models/wakeword"}
def f(d, sw, truth, ts): return {"features_dir": d, "sampling_weight": sw, "penalty_weight": 1.0, "truth": truth, "truncation_strategy": ts, "type": "mmap"}
c["features"] = [f("generated_augmented_features", 2.0, True, "truncate_start"), f("negative_datasets/speech", 10.0, False, "random"),
    f("negative_datasets/dinner_party", 10.0, False, "random"), f("negative_datasets/no_speech", 5.0, False, "random"),
    f("negative_datasets/dinner_party_eval", 0.0, False, "split")]
c.update({"training_steps": [10000], "positive_class_weight": [1], "negative_class_weight": [20], "learning_rates": [0.001],
    "batch_size": 128, "time_mask_max_size": [0], "time_mask_count": [0], "freq_mask_max_size": [0], "freq_mask_count": [0],
    "eval_step_interval": 500, "clip_duration_ms": 1500, "target_minimization": 0.9, "minimization_metric": None,
    "maximization_metric": "average_viable_recall"})
yaml.dump(c, open("training_parameters.yaml", "w"))
