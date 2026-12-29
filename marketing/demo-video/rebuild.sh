#!/usr/bin/env bash
set -euo pipefail

ROOT="$(cd "$(dirname "$0")" && pwd)"
cd "$ROOT"

if [[ "${1:-}" != "--assemble-only" ]]; then
  if [[ ! -d node_modules/playwright ]]; then
    npm install --no-fund --no-audit playwright
    npx playwright install chromium
  fi
  node record.mjs
fi

python3 narrate.py
bash assemble.sh
echo "Videos ready in marketing/demo-video/output/final and public/videos/demo"
