# Work row W-1119: the voices of a meeting, on this box. The code comes from voice-assistant/ (mounted read-only).
# The speaker model is Resemblyzer, the same one the room speaker makes voice prints with, so the prints compare.
FROM python:3.11-slim-bookworm
RUN apt-get update -qq \
 && apt-get install -y -qq --no-install-recommends gcc libc6-dev libsndfile1 >/dev/null \
 && pip install --no-cache-dir -q "numpy<2.4" "setuptools<81" \
 && pip install --no-cache-dir -q torch --index-url https://download.pytorch.org/whl/cpu \
 && pip install --no-cache-dir -q resemblyzer==0.1.4 \
 && apt-get purge -y -qq gcc libc6-dev >/dev/null && apt-get autoremove -y -qq >/dev/null && rm -rf /var/lib/apt/lists/*
RUN useradd --system --create-home voices
USER voices
WORKDIR /app
ENV PYTHONDONTWRITEBYTECODE=1 NUMBA_CACHE_DIR=/tmp OMP_NUM_THREADS=2
CMD ["python", "-m", "statecraft_voice.meeting_voices", "--host", "0.0.0.0", "--port", "10302"]
