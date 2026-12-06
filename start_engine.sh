#!/bin/sh
cd "$(dirname "$0")"
while true; do php engine.php; echo "Moteur arrêté, redémarrage dans 3 s..."; sleep 3; done
