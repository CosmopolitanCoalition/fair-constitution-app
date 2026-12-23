#!/bin/sh
# Work row W-0976: the speaker bench on the voices of one household, in one command.
#   sh voice-assistant/tools/speaker_bench/household.sh anna ben cara dan
# Each person reads 13 phrases (about two minutes). Then the bench runs in a container (the first run downloads the
# tools and the models: about 1 GB). The numbers are printed and kept in ~/speaker-bench/results-household.json.
# Then every recording and every voice print of the run is deleted. No audio leaves this box. When the bench stops
# before its end the recordings stay, so nobody reads the phrases again: run the same command once more.
set -eu
[ $# -ge 2 ] || { echo "Give the names of two or more people (four or more for the full measure)."; exit 2; }
HERE="$(cd "$(dirname "$0")" && pwd)"
WORK="${SPEAKER_BENCH_DIR:-$HOME/speaker-bench}"
mkdir -p "$WORK"
for name in "$@"; do
  python3 "$HERE/record_samples.py" record --out "$WORK/samples" --name "$name"
done
python3 "$HERE/record_samples.py" list --out "$WORK/samples"
rm -f "$WORK"/emb-household-*.json
docker run --rm --cpus 2 -e BENCH_SAMPLES=samples -v "$WORK":/work -v "$HERE":/tools:ro python:3.11-bookworm bash /tools/run.sh || {
  rm -f "$WORK"/emb-household-*.json*
  echo "The bench did not finish (the reason is in $WORK/bench.log). The recordings stay in $WORK/samples."
  echo "Run the same command again to go on. To delete the recordings now:"
  echo "  python3 $HERE/record_samples.py delete --out $WORK/samples"
  exit 1
}
grep -E "EER|ALL-DONE|failed" "$WORK/bench.log" | tail -20
rm -f "$WORK"/emb-household-*.json*
python3 "$HERE/record_samples.py" delete --out "$WORK/samples"
