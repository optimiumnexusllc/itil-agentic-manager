#!/bin/sh
# Palette de la console et, sur un grand écran, une police lisible
lib=/usr/local/lib/itil-os/console
setvtrgb "$lib/vtrgb"
width="$(cut -d, -f1 /sys/class/graphics/fb0/virtual_size 2> /dev/null || echo 0)"
font=/usr/share/consolefonts/Lat15-TerminusBold24x12.psf.gz
if [ "${width:-0}" -ge 1600 ] && [ -f "$font" ]; then
  for n in 1 2 3 4 5 6; do setfont -C "/dev/tty$n" "$font" 2> /dev/null || true; done
fi
exit 0
