"""Allows running the CLI as `python -m quixam_client`."""

import sys

from quixam_client.cli import main

if __name__ == "__main__":
    sys.exit(main())
