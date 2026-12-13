# Plan

## Goals
The aim of this project is not just to provide a built version of DOOM running on PHP, it's to provide a working "translation" so that anyone can download the repo - no distributed release - install the linuxdoom submodule, and then run the transformation (and game) on their own machine.

## Steps

### Optimize the source we're working from
1. Fix the massive inefficiencies with our AST so that the DX isn't like walking through treacle

### Foundations for memory and structs
2. Settle on a memory model and write unit tests for our allocator / de-allocator (we could also benchmark here)
3. Settle on an implementation of Serializable that will allow us to "cast" structs in PHP over our chosen memory model - this should do everything we need for C structs and DOOM

### Back to the translation
4. Fix the shape of the struct translation and correctly emit all structs
5. Fix the deprecation warnings
6. Fix the duplicate typedefs and structs
7. Fix the enum translations
8. Swap out assertKind for something better
9. Observe how much memory this is using now that we've optimized and fixed a bunch of stuff
10. Fix the path cache being broken when the AST is regeneratedd
11. Fix the docker file and build script

Once we're past that we can start building.
