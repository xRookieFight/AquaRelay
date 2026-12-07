#!/bin/sh
set -eu

APP_DIR="/app"
DATA_DIR="/app/data"

mkdir -p "$DATA_DIR"
cd "$DATA_DIR"

echo "Starting AquaRelay..."
exec php "$APP_DIR/AquaRelay.phar"
