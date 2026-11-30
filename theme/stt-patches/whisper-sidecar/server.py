#!/usr/bin/env python3
"""SkyScale local Whisper sidecar — faster-whisper over HTTP on 127.0.0.1.

Endpoints:
  GET  /health
  POST /jobs   JSON { "path": "/abs/audio.ogg", "language": "ru", "model": "small" }
  GET  /jobs/{id}

Stereo MixMonitor recordings are transcribed per channel, then rebuilt into
non-overlapping chat turns (crosstalk dropped by local RMS dominance).
Channel tags follow ModuleCloudSpeechToText + this PBX MixMonitor layout:
  physical left  (FL / internal / employee) → channel 1
  physical right (FR / external / customer) → channel 2
  (EmployeeChannelResolver: 1=employee for typical outbound.)
"""

from __future__ import annotations

import json
import os
import queue
import threading
import time
import traceback
import uuid
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from pathlib import Path
from typing import Any
from urllib.parse import urlparse

HOST = os.environ.get("WHISPER_HOST", "127.0.0.1")
PORT = int(os.environ.get("WHISPER_PORT", "8791"))
DEFAULT_MODEL = os.environ.get("WHISPER_MODEL", "small")
DEFAULT_LANGUAGE = os.environ.get("WHISPER_LANGUAGE", "ru")
ALLOWED_PREFIXES = [
    p
    for p in os.environ.get(
        "WHISPER_ALLOWED_PREFIXES",
        "/storage/usbdisk1/mikopbx,/var/spool/mikopbx/storage,/tmp",
    ).split(",")
    if p
]
MAX_DURATION_SEC = int(os.environ.get("WHISPER_MAX_DURATION_SEC", "5400"))
JOB_TTL_SEC = int(os.environ.get("WHISPER_JOB_TTL_SEC", "7200"))
JOB_TIMEOUT_SEC = int(os.environ.get("WHISPER_JOB_TIMEOUT_SEC", "1800"))
OOM_FALLBACK_MODEL = os.environ.get("WHISPER_OOM_FALLBACK_MODEL", "tiny")

_jobs: dict[str, dict[str, Any]] = {}
_jobs_lock = threading.Lock()
_work_q: queue.Queue[str] = queue.Queue(maxsize=32)
_SPOOL = Path(os.environ.get("WHISPER_SPOOL", str(Path(__file__).resolve().parent / "jobs")))
_model_cache: dict[str, Any] = {}
_model_lock = threading.Lock()


def _log(msg: str) -> None:
    print(f"[whisper-sidecar] {msg}", flush=True)


def _allowed_path(path: str) -> bool:
    try:
        real = str(Path(path).resolve())
    except Exception:
        return False
    for prefix in ALLOWED_PREFIXES:
        base = str(Path(prefix).resolve()) if Path(prefix).exists() else prefix.rstrip("/")
        if real == base or real.startswith(base + os.sep):
            return True
    return False


def _get_model(name: str):
    from faster_whisper import WhisperModel

    key = name.strip() or DEFAULT_MODEL
    if key not in ("tiny", "base", "small", "medium"):
        key = DEFAULT_MODEL
    with _model_lock:
        if key not in _model_cache:
            _log(f"loading model={key} device=cpu compute_type=int8")
            _model_cache[key] = WhisperModel(key, device="cpu", compute_type="int8")
        return _model_cache[key]


def _is_oom(exc: BaseException) -> bool:
    msg = str(exc).lower()
    return isinstance(exc, MemoryError) or "out of memory" in msg or "cannot allocate" in msg


def _ffprobe_channels(path: str) -> int:
    import subprocess

    try:
        out = subprocess.check_output(
            [
                "ffprobe",
                "-v",
                "error",
                "-select_streams",
                "a:0",
                "-show_entries",
                "stream=channels",
                "-of",
                "csv=p=0",
                path,
            ],
            stderr=subprocess.DEVNULL,
        )
        n = int((out.decode("utf-8", "ignore") or "1").strip().splitlines()[0] or "1")
        return max(1, n)
    except Exception:  # noqa: BLE001
        return 1


def _load_audio_f32(
    path: str,
    sampling_rate: int = 16000,
    *,
    channels: int = 1,
    pan: str | None = None,
):
    import numpy as np
    import subprocess

    cmd = [
        "ffmpeg",
        "-nostdin",
        "-threads",
        "1",
        "-i",
        path,
    ]
    if pan:
        cmd.extend(["-af", f"pan={pan}"])
    cmd.extend(
        [
            "-f",
            "f32le",
            "-acodec",
            "pcm_f32le",
            "-ac",
            str(max(1, channels)),
            "-ar",
            str(sampling_rate),
            "-",
        ]
    )
    try:
        raw = subprocess.check_output(cmd, stderr=subprocess.DEVNULL)
    except Exception as exc:  # noqa: BLE001
        raise RuntimeError(f"ffmpeg decode failed: {exc}") from exc
    return np.frombuffer(raw, dtype=np.float32)


def _transcribe_audio(
    model: Any,
    audio: Any,
    language: str | None,
    *,
    channel: int | None,
) -> tuple[list[dict[str, Any]], Any]:
    """Return word-level rows {start_ms,end_ms,text,channel,prob} plus info."""
    if audio.size == 0:
        return [], None
    peak = float(abs(audio).max()) if hasattr(audio, "max") else 0.0
    if peak < 1e-4:
        return [], None
    # Telephony RU: stronger beam + prompt cuts slurred fragments like «лебля»/«самозанит».
    initial_prompt = "Телефонный разговор на русском языке."
    segments_iter, info = model.transcribe(
        audio,
        language=language,
        vad_filter=True,
        vad_parameters=dict(
            min_silence_duration_ms=450,
            speech_pad_ms=200,
        ),
        beam_size=5,
        best_of=5,
        patience=1.0,
        temperature=0.0,
        condition_on_previous_text=False,
        initial_prompt=initial_prompt,
        word_timestamps=True,
        compression_ratio_threshold=2.4,
        log_prob_threshold=-0.8,
        no_speech_threshold=0.6,
    )
    words: list[dict[str, Any]] = []
    for seg in segments_iter:
        if float(getattr(seg, "end", 0.0) or 0.0) > MAX_DURATION_SEC:
            break
        seg_words = getattr(seg, "words", None) or []
        if seg_words:
            for w in seg_words:
                text = (getattr(w, "word", None) or "").strip()
                if not text:
                    continue
                start_ms = max(0, int(float(getattr(w, "start", 0.0) or 0.0) * 1000))
                end_ms = max(start_ms, int(float(getattr(w, "end", 0.0) or 0.0) * 1000))
                if end_ms / 1000.0 > MAX_DURATION_SEC:
                    continue
                prob = float(getattr(w, "probability", 0.0) or 0.0)
                words.append(
                    {
                        "start_ms": start_ms,
                        "end_ms": end_ms,
                        "text": text,
                        "channel": channel,
                        "prob": prob,
                    }
                )
            continue
        start_ms = max(0, int(seg.start * 1000))
        end_ms = max(start_ms, int(seg.end * 1000))
        text = (seg.text or "").strip()
        if text and end_ms / 1000.0 <= MAX_DURATION_SEC:
            words.append(
                {
                    "start_ms": start_ms,
                    "end_ms": end_ms,
                    "text": text,
                    "channel": channel,
                    "prob": 0.5,
                }
            )
    return words, info


def _local_rms(audio: Any, start_ms: int, end_ms: int, sampling_rate: int = 16000) -> float:
    import numpy as np

    if audio is None or getattr(audio, "size", 0) == 0:
        return 0.0
    a0 = max(0, int(start_ms * sampling_rate / 1000))
    a1 = min(int(audio.size), max(a0 + 1, int(end_ms * sampling_rate / 1000)))
    sl = audio[a0:a1]
    if sl.size == 0:
        return 0.0
    return float(np.sqrt(np.mean(np.square(sl))))


def _pick_dominant_words(
    words: list[dict[str, Any]],
    left_audio: Any,
    right_audio: Any,
) -> list[dict[str, Any]]:
    """Drop crosstalk: keep a word only if its channel is louder at that moment."""
    if not words:
        return []
    # Provider ch1 = employee = physical left; ch2 = customer = physical right.
    # MixMonitor on this PBX: FL=internal(employee), FR=external(customer).
    by_ch_audio = {1: left_audio, 2: right_audio}
    kept: list[dict[str, Any]] = []
    for w in sorted(words, key=lambda x: (x["start_ms"], x["end_ms"], x["channel"] or 0)):
        ch = w.get("channel")
        if ch not in (1, 2):
            kept.append(w)
            continue
        own = _local_rms(by_ch_audio.get(ch), w["start_ms"], w["end_ms"])
        other = _local_rms(by_ch_audio.get(2 if ch == 1 else 1), w["start_ms"], w["end_ms"])
        prob = float(w.get("prob") or 0)
        # Drop clearly wrong/crosstalk words; keep near-ties when confidence is decent.
        if prob > 0.0 and prob < 0.18 and own < other:
            continue
        if own >= other * 1.08 or (own >= other * 0.80 and prob >= 0.40):
            kept.append(w)
    return kept


def _words_to_turns(
    words: list[dict[str, Any]],
    *,
    max_gap_ms: int = 600,
) -> list[dict[str, Any]]:
    """Merge consecutive same-channel words into chat turns (no overlapping spans)."""
    if not words:
        return []
    ordered = sorted(words, key=lambda x: (x["start_ms"], x["end_ms"], x["channel"] or 0))
    turns: list[dict[str, Any]] = []
    cur: dict[str, Any] | None = None
    for w in ordered:
        text = (w.get("text") or "").strip()
        if not text:
            continue
        ch = w.get("channel")
        if (
            cur is not None
            and cur.get("channel") == ch
            and w["start_ms"] <= int(cur["end_ms"]) + max_gap_ms
        ):
            if cur["text"] and not text.startswith((".", ",", "!", "?", "…", ":", ";")):
                cur["text"] += " "
            cur["text"] += text.lstrip()
            cur["end_ms"] = max(int(cur["end_ms"]), int(w["end_ms"]))
            continue
        if cur is not None:
            turns.append(cur)
        cur = {
            "start_ms": int(w["start_ms"]),
            "end_ms": int(w["end_ms"]),
            "text": text,
            "channel": ch,
        }
    if cur is not None:
        turns.append(cur)

    fixed: list[dict[str, Any]] = []
    for t in turns:
        item = dict(t)
        if fixed and item["channel"] != fixed[-1]["channel"] and item["start_ms"] < fixed[-1]["end_ms"]:
            item["start_ms"] = fixed[-1]["end_ms"]
            if item["end_ms"] < item["start_ms"]:
                item["end_ms"] = item["start_ms"] + 1
        if (item.get("text") or "").strip():
            fixed.append(item)
    return fixed


def _run_transcribe(path: str, language: str, model_name: str) -> dict[str, Any]:
    model = _get_model(model_name)
    lang = None if language in ("", "auto") else language
    nch = _ffprobe_channels(path)
    chunks: list[dict[str, Any]] = []
    info = None

    if nch >= 2:
        _log(f"stereo path detected channels={nch}; word-turns L→1(employee) R→2(customer)")
        left = _load_audio_f32(path, pan="mono|c0=FL")
        right = _load_audio_f32(path, pan="mono|c0=FR")
        # MixMonitor on this PBX: left=internal(employee), right=external(customer).
        # Provider channels: 1=employee, 2=customer (CompletedResultWriter.speaker).
        left_words, left_info = _transcribe_audio(model, left, lang, channel=1)
        right_words, right_info = _transcribe_audio(model, right, lang, channel=2)
        info = left_info or right_info
        words = _pick_dominant_words(left_words + right_words, left, right)
        chunks = _words_to_turns(words)
        _log(
            f"stereo words L(emp)={len(left_words)} R(cust)={len(right_words)} "
            f"kept={len(words)} turns={len(chunks)}"
        )
        if not chunks:
            _log("stereo produced no turns; falling back to mono mix")
            mono = _load_audio_f32(path, channels=1)
            mono_words, info = _transcribe_audio(model, mono, lang, channel=None)
            chunks = _words_to_turns(mono_words)
    else:
        mono = _load_audio_f32(path, channels=1)
        mono_words, info = _transcribe_audio(model, mono, lang, channel=None)
        chunks = _words_to_turns(mono_words)

    if not chunks and info is None:
        raise RuntimeError("empty audio after decode")

    duration_ms = 0
    if info is not None:
        duration_ms = int(getattr(info, "duration", 0) * 1000)
    if chunks:
        duration_ms = max(duration_ms, max(int(c["end_ms"]) for c in chunks))
    chunks = _scrub_trailing_meta(chunks)
    texts = [c["text"] for c in chunks]
    return {
        "language": getattr(info, "language", language or "ru") if info is not None else (language or "ru"),
        "duration_ms": duration_ms,
        "plain_text": " ".join(texts).strip(),
        "chunks": chunks,
        "model": model_name,
        "channel_count": 2 if any(c.get("channel") in (1, 2) for c in chunks) else 1,
    }


def _scrub_trailing_meta(chunks: list[dict[str, Any]]) -> list[dict[str, Any]]:
    """Drop trailing phone/extension digit runs Whisper sometimes invents."""
    import re

    if not chunks:
        return chunks
    out = [dict(c) for c in chunks]
    last = out[-1]
    text = str(last.get("text") or "")
    cleaned = re.sub(r"(?:\s*\b\d{3,11}\b){2,}\s*$", "", text).strip(" ,.;:—-")
    if cleaned != text:
        if cleaned:
            last["text"] = cleaned
        else:
            out.pop()
    return out


def _transcribe(path: str, language: str, model_name: str) -> dict[str, Any]:
    try:
        return _run_transcribe(path, language, model_name)
    except Exception as exc:  # noqa: BLE001
        if model_name != OOM_FALLBACK_MODEL and _is_oom(exc):
            _log(f"OOM on model={model_name}, falling back to {OOM_FALLBACK_MODEL}")
            return _run_transcribe(path, language, OOM_FALLBACK_MODEL)
        raise


def _worker() -> None:
    while True:
        job_id = _work_q.get()
        with _jobs_lock:
            job = _jobs.get(job_id)
            if job is None:
                _work_q.task_done()
                continue
            job["status"] = "running"
            job["started_at"] = time.time()
            _persist(job_id, job)
            path = job["path"]
            language = job["language"]
            model_name = job["model"]
        try:
            result_box: dict[str, Any] = {}
            error_box: dict[str, str] = {}

            def _do() -> None:
                try:
                    result_box["result"] = _transcribe(path, language, model_name)
                except Exception as exc:  # noqa: BLE001
                    error_box["error"] = str(exc)
                    error_box["trace"] = traceback.format_exc()

            t = threading.Thread(target=_do, name=f"whisper-job-{job_id[:8]}", daemon=True)
            t.start()
            t.join(timeout=JOB_TIMEOUT_SEC)
            if t.is_alive():
                with _jobs_lock:
                    job = _jobs.get(job_id)
                    if job is not None:
                        job["status"] = "failed"
                        job["error"] = f"timeout after {JOB_TIMEOUT_SEC}s"
                        job["finished_at"] = time.time()
                        _persist(job_id, job)
                _log(f"job {job_id} timed out after {JOB_TIMEOUT_SEC}s")
            elif "error" in error_box:
                with _jobs_lock:
                    job = _jobs.get(job_id)
                    if job is not None:
                        job["status"] = "failed"
                        job["error"] = error_box["error"]
                        job["finished_at"] = time.time()
                        _persist(job_id, job)
                _log(f"job {job_id} failed: {error_box['error']}\n{error_box.get('trace', '')}")
            else:
                result = result_box["result"]
                with _jobs_lock:
                    job = _jobs.get(job_id)
                    if job is not None:
                        job["status"] = "completed"
                        job["result"] = result
                        job["finished_at"] = time.time()
                        _persist(job_id, job)
                _log(f"job {job_id} completed chunks={len(result.get('chunks', []))}")
        finally:
            _work_q.task_done()
            _gc_jobs()


def _persist(job_id: str, job: dict[str, Any]) -> None:
    try:
        _SPOOL.mkdir(parents=True, exist_ok=True)
        dest = _SPOOL / f"{job_id}.json"
        tmp = dest.with_suffix(".tmp")
        tmp.write_text(json.dumps(job, ensure_ascii=False), encoding="utf-8")
        tmp.replace(dest)
    except Exception as exc:  # noqa: BLE001
        _log(f"persist {job_id} failed: {exc}")


def _drop_persisted(job_id: str) -> None:
    try:
        (_SPOOL / f"{job_id}.json").unlink(missing_ok=True)
    except Exception:
        pass


def _load_persisted() -> None:
    if not _SPOOL.is_dir():
        return
    now = time.time()
    for path in _SPOOL.glob("*.json"):
        try:
            job = json.loads(path.read_text(encoding="utf-8"))
        except Exception:
            continue
        if not isinstance(job, dict):
            continue
        finished = job.get("finished_at")
        if finished and now - float(finished) > JOB_TTL_SEC:
            path.unlink(missing_ok=True)
            continue
        job_id = path.stem
        if job.get("status") == "running":
            job["status"] = "queued"
        _jobs[job_id] = job
        if job.get("status") == "queued":
            try:
                _work_q.put_nowait(job_id)
            except queue.Full:
                _log(f"restore queue full, left {job_id} on disk")


def _gc_jobs() -> None:
    now = time.time()
    with _jobs_lock:
        dead = [
            jid
            for jid, job in _jobs.items()
            if job.get("finished_at") and now - float(job["finished_at"]) > JOB_TTL_SEC
        ]
        for jid in dead:
            del _jobs[jid]
            _drop_persisted(jid)


class Handler(BaseHTTPRequestHandler):
    protocol_version = "HTTP/1.1"

    def log_message(self, fmt: str, *args: Any) -> None:
        _log("%s - %s" % (self.address_string(), fmt % args))

    def _send(self, code: int, payload: dict[str, Any]) -> None:
        body = json.dumps(payload, ensure_ascii=False).encode("utf-8")
        self.send_response(code)
        self.send_header("Content-Type", "application/json; charset=utf-8")
        self.send_header("Content-Length", str(len(body)))
        self.send_header("Connection", "close")
        self.end_headers()
        self.wfile.write(body)

    def do_GET(self) -> None:  # noqa: N802
        parsed = urlparse(self.path)
        if parsed.path == "/health":
            self._send(
                200,
                {
                    "ok": True,
                    "model_default": DEFAULT_MODEL,
                    "queue": _work_q.qsize(),
                    "jobs": len(_jobs),
                },
            )
            return
        if parsed.path.startswith("/jobs/"):
            job_id = parsed.path[len("/jobs/") :].strip("/")
            with _jobs_lock:
                job = _jobs.get(job_id)
                if job is None:
                    self._send(404, {"ok": False, "error": "not_found"})
                    return
                payload = {
                    "ok": True,
                    "id": job_id,
                    "status": job["status"],
                    "error": job.get("error"),
                    "result": job.get("result"),
                }
            self._send(200, payload)
            return
        self._send(404, {"ok": False, "error": "not_found"})

    def do_POST(self) -> None:  # noqa: N802
        parsed = urlparse(self.path)
        if parsed.path != "/jobs":
            self._send(404, {"ok": False, "error": "not_found"})
            return
        length = int(self.headers.get("Content-Length") or "0")
        raw = self.rfile.read(length) if length > 0 else b"{}"
        try:
            data = json.loads(raw.decode("utf-8") or "{}")
        except Exception:
            self._send(400, {"ok": False, "error": "invalid_json"})
            return
        path = str(data.get("path") or "").strip()
        language = str(data.get("language") or DEFAULT_LANGUAGE).strip() or DEFAULT_LANGUAGE
        model = str(data.get("model") or DEFAULT_MODEL).strip() or DEFAULT_MODEL
        if not path or not os.path.isfile(path):
            self._send(400, {"ok": False, "error": "file_not_found"})
            return
        if not _allowed_path(path):
            self._send(403, {"ok": False, "error": "path_not_allowed"})
            return
        job_id = str(uuid.uuid4())
        with _jobs_lock:
            _jobs[job_id] = {
                "status": "queued",
                "path": path,
                "language": language,
                "model": model,
                "created_at": time.time(),
            }
            _persist(job_id, _jobs[job_id])
        try:
            _work_q.put_nowait(job_id)
        except queue.Full:
            with _jobs_lock:
                _jobs.pop(job_id, None)
            _drop_persisted(job_id)
            self._send(503, {"ok": False, "error": "queue_full"})
            return
        self._send(202, {"ok": True, "id": job_id, "status": "queued"})


def main() -> None:
    _load_persisted()
    threading.Thread(target=_worker, name="whisper-worker", daemon=True).start()
    server = ThreadingHTTPServer((HOST, PORT), Handler)
    _log(f"listening on http://{HOST}:{PORT}")
    server.serve_forever()


if __name__ == "__main__":
    main()
