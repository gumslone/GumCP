# Stand-in with the method names of Waveshare's epd2in7_V2 driver (see _base.py).
from ._base import Base, rec


class EPD(Base):
    width, height = 176, 264

    def init(self):
        rec("init")

    def display(self, buf):
        rec("display")

    def display_Base(self, buf):
        rec("display_Base")

    def display_Partial(self, buf, x0, y0, x1, y1):
        rec("display_Partial", x0, y0, x1, y1)
