# Stand-in for the Waveshare e-paper library, used only by scripts/ssh-inttest.sh
# to check which driver calls epaper-push.py makes. Every call is recorded.
LOG = "/tmp/epd-calls.txt"


def rec(*args):
    with open(LOG, "a") as f:
        f.write(" ".join(str(a) for a in args) + "\n")


class Base:
    def getbuffer(self, img):
        rec("getbuffer", img.size[0], img.size[1])
        return "buf"

    def sleep(self):
        rec("sleep")
