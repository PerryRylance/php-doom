# PHP-DOOM
This project contains a working translator that builds DOOM in PHP from the original C source, the resulting build is playable via an X server.

## Playing
Building downloads the 1.9 shareware WAD from the internet.

```
git clone https://github.com/PerryRylance/php-doom
cd php-doom
git submodule update --init --recursive
docker build -t php-doom .
```

Then give the container the address of your X server in `DISPLAY` and, if you have one, your WAD (leave the `-v` out to play the shareware episode), and it plays Doom's own attract loop (title, demos, credits) in a 640x400 window, in real time (about 30 frames a second):

### Quick start

| Your machine | X server | Run |
|---|---|---|
| **Windows** | VcXsrv or X410 (or WSLg, below). In VcXsrv: "Multiple windows", "Disable access control" | `docker run --rm -e DISPLAY=host.docker.internal:0 php-doom` |
| **Windows, WSL 2 with WSLg** (Windows 11), from a WSL shell | built in | `docker run --rm -e DISPLAY=$DISPLAY -v /tmp/.X11-unix:/tmp/.X11-unix -v /mnt/wslg:/mnt/wslg php-doom` |
| **macOS** | XQuartz: enable "Allow connections from network clients" in its settings, then `xhost +localhost` | `docker run --rm -e DISPLAY=host.docker.internal:0 php-doom` |
| **Linux** | the one you are in; `xhost +local:docker` | `docker run --rm -e DISPLAY=$DISPLAY -v /tmp/.X11-unix:/tmp/.X11-unix php-doom` |

### Bring your own WAD

| Your machine | X server | Run |
|---|---|---|
| **Windows** | VcXsrv or X410 (or WSLg, below). In VcXsrv: "Multiple windows", "Disable access control" | `docker run --rm -e DISPLAY=host.docker.internal:0 -v "${PWD}/DOOM.WAD:/app/DOOM.WAD:ro" php-doom` |
| **Windows, WSL 2 with WSLg** (Windows 11), from a WSL shell | built in | `docker run --rm -e DISPLAY=$DISPLAY -v /tmp/.X11-unix:/tmp/.X11-unix -v /mnt/wslg:/mnt/wslg -v "$PWD/DOOM.WAD:/app/DOOM.WAD:ro" php-doom` |
| **macOS** | XQuartz: enable "Allow connections from network clients" in its settings, then `xhost +localhost` | `docker run --rm -e DISPLAY=host.docker.internal:0 -v "$PWD/DOOM.WAD:/app/DOOM.WAD:ro" php-doom` |
| **Linux** | the one you are in; `xhost +local:docker` | `docker run --rm -e DISPLAY=$DISPLAY -v /tmp/.X11-unix:/tmp/.X11-unix -v "$PWD/DOOM.WAD:/app/DOOM.WAD:ro" php-doom` |

## How?
This project has the original DOOM C source as a submodule, with a small handful of changes patched in so that `clang-18` can read it cleanly and to hoist types such as the `name8_t` union out into something the translator can lay out.

It uses `clang` to produce an AST, and a collection of PHP scripts to transform that into PHP inside `build/`.

It runs a tiered variable model, we use plain PHP variables and arrays wherever possible, for anything that DOOM uses to perform pointer tricks, we run an emulated linear memory model to faithfully reproduce the outcome.

The build was verified inside a harness against per-tic state hashes obtained from running the original game. All four demos, plus a scripted-keyboard run match the native game on every tic, frame and random-number call against the shareware and retail WADs.

## Why?
Following a long line of DOOM ports to various different places, I noticed nobody has done it for PHP yet!

I have been developing with PHP since 4.0 and am an enjoyer of the language and the ecosystem around it.

## Limitations
- No sound or music
- No networking or multiplayer
- No mouse

## Testing
Tests can be run via `docker run --rm php-doom composer check`. 

`composer check` (tests and static analysis), `composer analyse:built`, and, with the WAD mounted, `composer verify:port`, which plays all four demos through the original and through the port and compares them:

```
docker run --rm -v "$PWD/DOOM.WAD:/app/DOOM.WAD:ro" php-doom composer verify:port
```

## License
Licensed under GPL-2.0. DOOM's source is © ZeniMax Media / id Software, also GPL-2.0. Not affiliated with id Software or ZeniMax.

## Notes
With thanks to [Diego Crespo](https://www.deusinmachina.net/p/lets-compile-linux-doom)
