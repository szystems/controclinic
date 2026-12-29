# Video demo de ControClinic

Pipeline para rehacer el video sin grabar todo otra vez.

La clínica de grabación es **Aura Clinic** (`aura-clinic`). Los datos son ficticios.
Incluye plantillas de historial para varias especialidades.

## Piezas

| Archivo | Qué se puede cambiar |
|---|---|
| `script.json` | Textos, narración, rutas y duración de cada escena |
| `record.mjs` | Recorrido de Playwright. Graba un clip por escena e idioma |
| `narrate.py` | Voz neuronal gratuita (`edge-tts`). Regenera solo el audio |
| `assets/controclinic-logo.png` | Logo que sale en la intro y el cierre |
| `assemble.sh` | Montaje FFmpeg: títulos, voz, subtítulos y loop del hero |
| `rebuild.sh` | Corre todo el flujo |

Los clips crudos quedan en `output/raw/{es,en}/`.
Los videos finales quedan en `output/final/` y se copian a `public/videos/demo/`.

## Rehacer

```bash
# 1. Clínica y datos
docker exec controclinic-app php artisan clinic:prepare-showcase --fresh

# 2. Video completo
# La primera vez: uv venv marketing/demo-video/.venv && uv pip install --python marketing/demo-video/.venv/bin/python edge-tts
./marketing/demo-video/rebuild.sh

# Solo voz y montaje, si las pantallas siguen bien
./marketing/demo-video/rebuild.sh --assemble-only

# Solo una escena
node marketing/demo-video/record.mjs --scene 03-patients --lang es
```

La contraseña local de Elena Vargas la imprime el comando `clinic:prepare-showcase`.

## Idioma en la home

La página usa el locale actual (`es` o `en`). El botón ES | EN ya cambia ese locale.
El video del modal y el loop del hero leen `public/videos/demo/demo-{locale}.mp4` y `hero-{locale}.mp4`.
