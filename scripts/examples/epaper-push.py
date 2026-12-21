#!/usr/bin/env python3
"""Push an image saved by the E-Paper designer to a Waveshare e-paper panel.

The designer (System -> E-Paper) saves images in the panel's own colours to
  user_scripts/epaper/<layout-id>.png            (all panels)
  user_scripts/epaper/<layout-id>.bmp            (black/white)
  user_scripts/epaper/<layout-id>-black.bmp      (3-colour: black layer)
  user_scripts/epaper/<layout-id>-color.bmp      (3-colour: red/yellow layer)
The layout id is shown under "Image saved on the Pi" after saving.

One-time setup on the Pi (SPI on, Waveshare library installed):
  sudo raspi-config  -> Interface Options -> SPI
  git clone https://github.com/waveshare/e-Paper ~/e-Paper
  sudo pip3 install ~/e-Paper/RaspberryPi_JetsonNano/python

Pair with cron (System -> Cron) to refresh the panel on a schedule.
"""
import importlib
import os
import sys

LAYOUT_ID = "put-the-layout-id-here"     # from the designer
DRIVER = "epd2in9_V2"                    # your panel's module in waveshare_epd
THREE_COLOUR = False                     # True for black/white/red or yellow panels

HERE = os.path.dirname(os.path.abspath(__file__))
OUT = os.path.join(HERE, "epaper")

try:
    from PIL import Image
    epd_module = importlib.import_module("waveshare_epd." + DRIVER)
except ImportError as e:
    print("Missing library:", e)
    print("Install Pillow and the Waveshare driver (see the comment at the top).")
    sys.exit(1)

epd = epd_module.EPD()
epd.init()
try:
    if THREE_COLOUR:
        black = Image.open(os.path.join(OUT, LAYOUT_ID + "-black.bmp"))
        color = Image.open(os.path.join(OUT, LAYOUT_ID + "-color.bmp"))
        epd.display(epd.getbuffer(black), epd.getbuffer(color))
    else:
        path = os.path.join(OUT, LAYOUT_ID + ".bmp")
        if not os.path.exists(path):          # 7-colour panels: PNG only
            path = os.path.join(OUT, LAYOUT_ID + ".png")
        epd.display(epd.getbuffer(Image.open(path)))
    print("Pushed", LAYOUT_ID, "to", DRIVER)
finally:
    epd.sleep()                               # e-paper keeps the image without power
