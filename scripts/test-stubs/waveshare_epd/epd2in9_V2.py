# Stand-in with the method names of Waveshare's epd2in9_V2 driver (see _base.py).
from ._base import Base, rec


class EPD(Base):
    width, height = 128, 296

    def init(self):
        rec("init")

    def display(self, buf):
        rec("display")

    def display_Base(self, buf):
        rec("display_Base")

    def display_Partial(self, buf):
        rec("display_Partial")
