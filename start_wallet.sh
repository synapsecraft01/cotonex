#!/bin/sh
cd "$(dirname "$0")/wallet-service"
exec node src/run-all.js
