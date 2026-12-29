#!/usr/bin/env bash
set -euo pipefail

ROOT="$(cd "$(dirname "$0")" && pwd)"
RAW="$ROOT/output/raw"
AUDIO="$ROOT/output/audio"
WORK="$ROOT/output/work"
FINAL="$ROOT/output/final"
LOGO="$ROOT/assets/controclinic-logo.png"
PUBLIC="/home/szott/proyectos/controclinic/public/videos/demo"

mkdir -p "$WORK" "$FINAL" "$PUBLIC"

duration() {
  ffprobe -v error -show_entries format=duration -of csv=p=0 "$1"
}

make_card() {
  local lang="$1" id="$2" title="$3" audio="$4" dest="$5"
  local dur
  dur="$(duration "$audio")"
  ffmpeg -nostdin -y -f lavfi -i "color=c=0xf8fafc:s=1440x900:d=${dur}" \
    -i "$LOGO" -i "$audio" \
    -filter_complex "[1:v]scale=760:-1[logo];[0:v][logo]overlay=(W-w)/2:(H-h)/2-50[base];[base]drawtext=fontfile=/usr/share/fonts/truetype/dejavu/DejaVuSans-Bold.ttf:text='${title}':fontcolor=0x0f766e:fontsize=42:x=(w-text_w)/2:y=h-180[v]" \
    -map "[v]" -map 2:a \
    -c:v libx264 -pix_fmt yuv420p -c:a aac -shortest "$dest" >/dev/null 2>&1
}

make_scene() {
  local lang="$1" id="$2" title="$3"
  local video="$RAW/$lang/$id.webm"
  local audio="$AUDIO/$lang/$id.mp3"
  local dest="$WORK/$lang/$id.mp4"
  local adur vdur hold
  adur="$(duration "$audio")"
  vdur="$(duration "$video")"
  hold="$(python3 - <<PY
adur=float("$adur")
vdur=float("$vdur")
print(max(adur + 0.35, min(vdur, adur + 1.2), 3.2))
PY
)"
  local start
  start="$(python3 - <<PY
vdur=float("$vdur")
hold=float("$hold")
print(max(vdur - hold, 0))
PY
)"
  mkdir -p "$WORK/$lang"
  ffmpeg -nostdin -y -ss "$start" -i "$video" -i "$audio" \
    -vf "scale=1440:900:force_original_aspect_ratio=decrease,pad=1440:900:(ow-iw)/2:(oh-ih)/2,drawtext=fontfile=/usr/share/fonts/truetype/dejavu/DejaVuSans.ttf:text='${title}':fontcolor=white:fontsize=28:box=1:boxcolor=0x111827@0.72:boxborderw=12:x=36:y=h-78" \
    -t "$hold" -c:v libx264 -pix_fmt yuv420p -c:a aac -shortest "$dest" >/dev/null 2>&1
}

assemble_lang() {
  local lang="$1"
  local list="$WORK/$lang/concat.txt"
  mkdir -p "$WORK/$lang"
  : > "$list"

  python3 - "$ROOT/script.json" "$lang" "$WORK" "$AUDIO" <<'PY'
import json, subprocess, sys
from pathlib import Path
script = json.loads(Path(sys.argv[1]).read_text())
lang, work, audio = sys.argv[2], Path(sys.argv[3]), Path(sys.argv[4])
# titles are burned by the shell functions; this helper only prints ids
print("ok")
PY

  local intro_title outro_title
  intro_title="$(python3 -c "import json; print(json.load(open('$ROOT/script.json'))['intro']['$lang']['title'])")"
  outro_title="$(python3 -c "import json; print(json.load(open('$ROOT/script.json'))['outro']['$lang']['title'])")"

  make_card "$lang" "00-intro" "$intro_title" "$AUDIO/$lang/00-intro.mp3" "$WORK/$lang/00-intro.mp4"
  echo "file '$WORK/$lang/00-intro.mp4'" >> "$list"

  python3 - "$ROOT/script.json" "$lang" <<'PY' > "$WORK/$lang/scenes.txt"
import json, sys
script = json.load(open(sys.argv[1]))
lang = sys.argv[2]
for scene in script["scenes"]:
    print(scene["id"] + "\t" + scene[lang]["title"])
PY

  while IFS=$'\t' read -r id title; do
    make_scene "$lang" "$id" "$title"
    echo "file '$WORK/$lang/$id.mp4'" >> "$list"
  done < "$WORK/$lang/scenes.txt"

  make_card "$lang" "99-outro" "$outro_title" "$AUDIO/$lang/99-outro.mp3" "$WORK/$lang/99-outro.mp4"
  echo "file '$WORK/$lang/99-outro.mp4'" >> "$list"

  ffmpeg -nostdin -y -f concat -safe 0 -i "$list" -c:v libx264 -pix_fmt yuv420p -c:a aac -movflags +faststart "$FINAL/demo-$lang.mp4" >/dev/null 2>&1

  # Hero loop: first two dashboard/calendar clips, muted.
  local dash_dur cal_dur dash_start cal_start
  dash_dur="$(duration "$RAW/$lang/01-dashboard.webm")"
  cal_dur="$(duration "$RAW/$lang/02-calendar.webm")"
  dash_start="$(python3 - <<PY
print(max(float("$dash_dur") - 6, 0))
PY
)"
  cal_start="$(python3 - <<PY
print(max(float("$cal_dur") - 6, 0))
PY
)"
  ffmpeg -nostdin -y -ss "$dash_start" -i "$RAW/$lang/01-dashboard.webm" -ss "$cal_start" -i "$RAW/$lang/02-calendar.webm" \
    -filter_complex "[0:v]trim=0:6,setpts=PTS-STARTPTS,scale=1280:800[v0];[1:v]trim=0:6,setpts=PTS-STARTPTS,scale=1280:800[v1];[v0][v1]concat=n=2:v=1:a=0[v]" \
    -map "[v]" -an -c:v libx264 -pix_fmt yuv420p -movflags +faststart "$FINAL/hero-$lang.mp4" >/dev/null 2>&1

  cp "$FINAL/demo-$lang.mp4" "$PUBLIC/demo-$lang.mp4"
  cp "$FINAL/hero-$lang.mp4" "$PUBLIC/hero-$lang.mp4"
  ffmpeg -nostdin -y -i "$FINAL/hero-$lang.mp4" -frames:v 1 "$PUBLIC/hero-$lang.jpg" >/dev/null 2>&1
  echo "assembled $lang"
}

assemble_lang es
assemble_lang en
