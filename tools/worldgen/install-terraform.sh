#!/bin/sh
set -eu
cd "$(dirname "$0")"
PHPRC="" exec ./bin/php7/bin/php terraform-setup/install.php
