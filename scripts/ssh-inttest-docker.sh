#!/usr/bin/env bash
# Run scripts/ssh-inttest.sh in a throwaway Debian bookworm container — the
# base of Raspberry Pi OS — with sshd, php-ssh2 and Debian's cron. Used by CI
# and runnable locally wherever Docker is available.
set -eu
ROOT="$(cd "$(dirname "$0")/.." && pwd)"

docker run --rm -v "$ROOT:/src:ro" debian:bookworm bash -c '
    set -e
    export DEBIAN_FRONTEND=noninteractive
    apt-get update -qq
    apt-get install -y -qq --no-install-recommends \
        php-cli php-ssh2 php-curl php-sqlite3 php-gd fonts-dejavu-core python3 python3-pil openssh-server cron curl ca-certificates procps >/dev/null
    bash /src/scripts/ssh-inttest.sh /src
'
