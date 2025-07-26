Best Emission Order:
Typedefs / Aliases

These define names used later by structs or functions.

Especially important if structs are typedef'd to abstract names (typedef struct foo_t Foo).

Enums

These are often used in struct fields or as constants.

Require no dependencies unless nested.

Structs / Unions

Group these together and resolve internal dependencies via topological sort.

They often refer to other structs or enums.

Global Variables / Constants

If any exist and are meaningful to initialize early.

Function Declarations

These typically rely on all the above types being defined.

Order doesn’t matter as much within this block in PHP — as long as the referenced types already exist.
