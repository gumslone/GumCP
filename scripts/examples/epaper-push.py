#!/usr/bin/env python3
"""Push an image saved by the E-Paper designer to a Waveshare e-paper panel.

Pick this script as the layout's push script in the designer (System ->
E-Paper) and schedule the layout there: after each render it runs as
    epaper-push.py <layout-id> <full|partial>
and reads the panel driver and refresh window from user_scripts/epaper/<id>.json.

Full refresh: the whole panel flashes and redraws (clears ghosting).
Partial refresh: only the widgets marked "partial refresh" in the designer
change, without flashing. Black/white panels only; colour panels always do a
full refresh. Schedule a full refresh now and then (e.g. hourly) to clear the
ghosting that partial refreshes leave behind.

One-time setup on the Pi (SPI on, Waveshare library installed):
  sudo raspi-config  -> Interface Options -> SPI
  git clone https://github.com/waveshare/e-Paper ~/e-Paper
  sudo pip3 install ~/e-Paper/RaspberryPi_JetsonNano/python
"""
import importlib
import json
import os
import sys

HERE = os.path.dirname(os.path.abspath(__file__))
OUT = os.path.join(HERE, "epaper")

if len(sys.argv) < 2:
    print("Usage: epaper-push.py <layout-id> [full|partial]")
    sys.exit(2)
LAYOUT_ID = sys.argv[1]

try:
    with open(os.path.join(OUT, LAYOUT_ID + ".json")) as f:
        META = json.load(f)
except (OSError, ValueError):
    META = {}

DRIVER = META.get("driver") or ""
MODE = sys.argv[2] if len(sys.argv) > 2 else META.get("mode", "full")
if not DRIVER:
    print("No panel driver set for this layout — choose your panel in the designer.")
    sys.exit(1)

try:
    from PIL import Image
    epd_module = importlib.import_module("waveshare_epd." + DRIVER)
except ImportError as e:
    print("Missing library:", e)
    print("Install Pillow and the Waveshare driver (see the comment at the top).")
    sys.exit(1)


def load(suffix):
    return Image.open(os.path.join(OUT, LAYOUT_ID + suffix))


def call(obj, *names):
    """First method of these names the driver has (they differ between models)."""
    for n in names:
        if hasattr(obj, n):
            return getattr(obj, n)
    return None


epd = epd_module.EPD()
try:
    palette = META.get("palette", "bw")

    if palette in ("bwr", "bwy"):
        # 3-colour panels: two layers, full refresh only.
        epd.init()
        epd.display(epd.getbuffer(load("-black.bmp")), epd.getbuffer(load("-color.bmp")))

    elif palette == "7c":
        epd.init()
        epd.display(epd.getbuffer(load(".png")))

    elif MODE == "partial":
        buf = epd.getbuffer(load(".bmp"))
        if DRIVER == "epd1in54_V2":
            epd.init(1)
            epd.displayPart(buf)
        elif DRIVER == "epd2in13_V2":
            epd.init(epd.PART_UPDATE)
            epd.displayPartial(buf)
        elif DRIVER in ("epd2in13_V3", "epd2in13_V4"):
            epd.init()
            epd.displayPartial(buf)
        elif DRIVER == "epd2in7_V2":
            # Takes an explicit window, in the panel's own (portrait) coordinates.
            x0, y0, x1, y1 = META.get("region") or (0, 0, epd.width, epd.height)
            img = load(".bmp")
            if img.size == (epd.height, epd.width):
                # getbuffer() turns a landscape image 90° counter-clockwise; turn the window too.
                w = img.size[0]
                x0, y0, x1, y1 = y0, w - x1, y1, w - x0
            epd.init()
            epd.display_Partial(buf, x0, y0, x1, y1)
        elif DRIVER == "epd5in83_V2":
            epd.init_Part()
            epd.display_Partial(buf)
        elif DRIVER == "epd7in5_V2":
            # Waveshare's example refreshes the whole window in partial mode:
            # no flash, and unchanged pixels stay as they are.
            epd.init_part()
            epd.display_Partial(buf, 0, 0, epd.width, epd.height)
        else:   # epd2in9_V2, epd4in2_V2 and drivers with the same calls
            epd.init()
            partial = call(epd, "display_Partial", "displayPartial", "displayPart")
            if partial is None:
                print(DRIVER, "has no partial refresh — doing a full refresh instead")
                epd.display(buf)
            else:
                partial(buf)

    else:
        # Full refresh. Where the driver has one, the "base image" call writes
        # both of the controller's image memories, which the next partial
        # refresh compares against.
        if DRIVER == "epd1in54_V2":
            epd.init(0)
        elif DRIVER == "epd2in13_V2":
            epd.init(epd.FULL_UPDATE)
        else:
            epd.init()
        buf = epd.getbuffer(load(".bmp"))
        base = call(epd, "displayPartBaseImage", "display_Base")
        (base or epd.display)(buf)

    print("Pushed", LAYOUT_ID, "to", DRIVER, "(" + (MODE if palette == "bw" else "full") + " refresh)")
finally:
    # Deep sleep (mode 1) keeps the image memory, so the next partial refresh
    # still has the current frame to compare against.
    epd.sleep()
