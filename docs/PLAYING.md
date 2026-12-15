# Playing PHP DOOM

The game is PHP running in Docker, and it shows itself the way any X program does: it opens a window on an **X server** and draws into it over the X protocol (through libX11 by FFI, `runtime/X11.php`). The X server is whatever you already have on your machine; there is nothing to install on the host except one if you don't. Nothing is exposed on a port.

Once. The build downloads the shareware episode (Doom v1.9's `doom1.wad`, free to share) into the image and checks its size and hashes, so the image plays with nothing mounted (and the build fails if the download isn't exactly that file). To play the whole game, put the DOOM.WAD you own (Ultimate Doom v1.9) in the project root and mount it as below: it is never in the image or the repository, and wins over the shareware one when it is there.

```
git submodule update --init --recursive
docker build -t php-doom .
```

Then give the container the address of your X server in `DISPLAY` and, if you have one, your WAD (leave the `-v` out to play the shareware episode), and it plays Doom's own attract loop (title, demos, credits) in a 640x400 window, in real time (about 30 frames a second):

| Your machine | X server | Run |
|---|---|---|
| **Windows** | VcXsrv or X410 (or WSLg, below). In VcXsrv: "Multiple windows", "Disable access control" | `docker run --rm -e DISPLAY=host.docker.internal:0 -v "${PWD}/DOOM.WAD:/app/DOOM.WAD:ro" php-doom` |
| **Windows, WSL 2 with WSLg** (Windows 11), from a WSL shell | built in | `docker run --rm -e DISPLAY=$DISPLAY -v /tmp/.X11-unix:/tmp/.X11-unix -v /mnt/wslg:/mnt/wslg -v "$PWD/DOOM.WAD:/app/DOOM.WAD:ro" php-doom` |
| **macOS** | XQuartz: enable "Allow connections from network clients" in its settings, then `xhost +localhost` | `docker run --rm -e DISPLAY=host.docker.internal:0 -v "$PWD/DOOM.WAD:/app/DOOM.WAD:ro" php-doom` |
| **Linux** | the one you are in; `xhost +local:docker` | `docker run --rm -e DISPLAY=$DISPLAY -v /tmp/.X11-unix:/tmp/.X11-unix -v "$PWD/DOOM.WAD:/app/DOOM.WAD:ro" php-doom` |

(PowerShell is `${PWD}`, bash and zsh `$PWD`. Display `:0` is the first one; use whichever number your X server says.)

The window takes the keyboard (click it if your window manager wants that): **Enter** or any key opens the menu from the attract loop, then New Game, and play with the original's keys: arrows to move and turn, **Ctrl** to fire, **Space** to use (open doors, press switches), **Shift** to run, **Alt** to strafe, **1-7** for weapons, **Tab** for the map, **Esc** for the menu, `F1`-`F12` as they were. There is no mouse, which is how it was first played.

Close the window to stop: the game ends and the container removes itself. Ctrl-C in its terminal, or `docker stop`, also stops it.

`-e SCALE=3` makes the window three times the size (the default is 2). The window is a fixed size; Doom's 320x200 is drawn at a whole number of pixels each, so it stays sharp.

If it says it can't open the display, the X server isn't running, isn't listening for TCP, or isn't allowing connections from the container (access control). Nothing about the game is wrong; that is an X server setting.

Only the Linux, TCP and unix-socket paths have been tried here (against a throwaway X server); the Windows and macOS rows are what those X servers document and have not been run on those systems.

## Checking it

`composer check` (tests and static analysis), `composer analyse:built`, and, with the WAD mounted, `composer verify:port`, which plays all four demos through the original and through the port and compares them:

```
docker run --rm -v "$PWD/DOOM.WAD:/app/DOOM.WAD:ro" php-doom composer verify:port
```
