apt install clang libx11-dev libxext-dev

clang \
  -g -Wall -Wno-implicit-int \
  -DNORMALUNIX -DLINUX \
  -Iexternal/doom/linuxdoom-1.10/include \
  -I/usr/include \
  -I/usr/include/x86_64-linux-gnu \
  -I/usr/include/X11 \
  -isystem $(clang -print-resource-dir)/include \
  -Xclang -ast-dump=json \
  -fsyntax-only \
  external/doom/linuxdoom-1.10/i_main.c \
> ast.json

clang \
  -g -Wall -Wno-implicit-int \
  -DNORMALUNIX -DLINUX \
  -Iexternal/doom/linuxdoom-1.10/include \
  -I/usr/include \
  -I/usr/include/x86_64-linux-gnu \
  -I/usr/include/X11 \
  -isystem $(clang -print-resource-dir)/include \
  -Xclang -ast-dump=json \
  -fsyntax-only \
  doom_combined.c \
> ast.json

clang \
  -g -Wall -Wno-implicit-int \
  -DNORMALUNIX -DLINUX \
  -Iexternal/doom/linuxdoom-1.10 \
  -I/usr/include \
  -I/usr/include/x86_64-linux-gnu \
  -I/usr/include/X11 \
  -isystem $(clang -print-resource-dir)/include \
  -Xclang -ast-dump=json \
  -fsyntax-only \
  doom_combined.c \
> ast.json

# (
#   echo "["
#   clang \
#     -g -Wall -Wno-implicit-int \
#     -DNORMALUNIX -DLINUX \
#     -Iexternal/doom/linuxdoom-1.10/include \
#     -I/usr/include \
#     -I/usr/include/x86_64-linux-gnu \
#     -I/usr/include/X11 \
#     -isystem $(clang -print-resource-dir)/include \
#     -Xclang -ast-dump=json \
#     -fsyntax-only \
#     external/doom/linuxdoom-1.10/*.c | \
#     sed 's/}{/},\n{/g'
#   echo "]"
# ) > ast.json

# TODO: Patch according to diffs in submodule
