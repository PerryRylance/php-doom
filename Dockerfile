RUN apt install php-cli clang libx11-dev libxext-dev && \
	git submodule update --init --recursive

RUN cd external/doom/linuxdoom-1.10 && \
	git apply ../../../patches/prep-doom.patch

RUN for file in external/doom/linuxdoom-1.10/*.c; do \
	base=$(basename "$file" .c) \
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
		"$file" > "build/ast/${base}.ast.json" \
	done
