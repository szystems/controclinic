#!/usr/bin/env python3
"""Generate local narration clips from script.json. Safe to rerun."""

from __future__ import annotations

import json
import shutil
import subprocess
import sys
from pathlib import Path

ROOT = Path(__file__).resolve().parent
SCRIPT = json.loads((ROOT / "script.json").read_text(encoding="utf-8"))
OUT = ROOT / "output" / "audio"

# Neural voices keep Spanish accents and read the brand more clearly than
# the old Windows desktop voices, which dropped letters in clínica / límite.
VOICES = {
    "es": "es-MX-DaliaNeural",
    "en": "en-US-JennyNeural",
}


def spoken_text(text: str, lang: str) -> str:
    """Keep on-screen ControClinic, but give each voice a readable brand name."""
    if lang == "en":
        return text.replace("ControClinic", "Contro Clinic")
    # After "con", Dalia tends to hear ControClinic as "control clínico".
    return text.replace("con ControClinic", "con Contro Clinic")


def edge_tts_bin() -> str | None:
    candidates = [
        shutil.which("edge-tts"),
        str(ROOT / ".venv" / "bin" / "edge-tts"),
        str(ROOT / ".venv" / "Scripts" / "edge-tts.exe"),
    ]
    for candidate in candidates:
        if candidate and Path(candidate).exists():
            return candidate
    return None


def neural_tts(text: str, lang: str, dest: Path) -> bool:
    edge = edge_tts_bin()
    if not edge:
        return False
    dest.parent.mkdir(parents=True, exist_ok=True)
    result = subprocess.run(
        [edge, "--voice", VOICES[lang], "--rate=-8%", "--text", text, "--write-media", str(dest)],
        capture_output=True,
        text=True,
    )
    return result.returncode == 0 and dest.exists() and dest.stat().st_size > 0


def windows_tts(text: str, lang: str, wav: Path) -> bool:
    powershell = shutil.which("powershell.exe")
    if not powershell:
        return False
    voice = "Microsoft Sabina Desktop" if lang == "es" else "Microsoft Zira Desktop"
    wav_win = subprocess.check_output(["wslpath", "-w", str(wav)], text=True).strip()
    script = (
        "Add-Type -AssemblyName System.Speech; "
        "[Console]::InputEncoding = [System.Text.Encoding]::UTF8; "
        "$s = New-Object System.Speech.Synthesis.SpeechSynthesizer; "
        f"$s.SelectVoice('{voice}'); "
        "$s.Rate = -1; "
        f"$s.SetOutputToWaveFile('{wav_win}'); "
        "$s.Speak([Console]::In.ReadToEnd()); "
        "$s.Dispose();"
    )
    result = subprocess.run(
        [powershell, "-NoProfile", "-Command", script],
        input=text,
        text=True,
        encoding="utf-8",
        capture_output=True,
    )
    return result.returncode == 0 and wav.exists() and wav.stat().st_size > 0


def synth(text: str, lang: str, dest: Path) -> None:
    dest.parent.mkdir(parents=True, exist_ok=True)
    if dest.exists():
        dest.unlink()

    spoken = spoken_text(text, lang)
    if neural_tts(spoken, lang, dest):
        return

    wav = dest.with_suffix(".wav")
    if windows_tts(spoken, lang, wav):
        subprocess.run(
            ["ffmpeg", "-y", "-i", str(wav), "-codec:a", "libmp3lame", "-q:a", "4", str(dest)],
            check=True,
            stdout=subprocess.DEVNULL,
            stderr=subprocess.DEVNULL,
        )
        wav.unlink(missing_ok=True)
        return

    raise RuntimeError(
        "No neural TTS found. Create marketing/demo-video/.venv and install edge-tts."
    )


def main() -> int:
    langs = sys.argv[1:] or ["es", "en"]
    for lang in langs:
        synth(SCRIPT["intro"][lang]["narration"], lang, OUT / lang / "00-intro.mp3")
        for scene in SCRIPT["scenes"]:
            synth(scene[lang]["narration"], lang, OUT / lang / f"{scene['id']}.mp3")
        synth(SCRIPT["outro"][lang]["narration"], lang, OUT / lang / "99-outro.mp3")
        print(f"narrated {lang}")
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
