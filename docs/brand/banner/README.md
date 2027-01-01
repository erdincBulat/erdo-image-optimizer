# Store images

- `banner.html` + `photos.jpg` → `assets/banner-772x250.png` and `banner-1544x500.png` (772x250 CSS px, device scale 1 and 2). `photos.jpg` was generated with Nano Banana (Gemini); text, score and alt label are HTML so they stay sharp and editable.
- `../icon-d/icon.svg` → `assets/icon.svg` (animated; frame 0 is the rest state). `../icon-d/render.py` writes the 128/256 PNGs and a small-size preview. The admin header mark `trunk/includes/views/logo.php` is the same drawing without animation.
- `../screenshots/shoot.py` → `assets/screenshot-1…8.png`: real plugin UI from the local demo site in a headline frame. Order = `== Screenshots ==` in `readme.txt`.
