# Third-party notices

NotePress is licensed under `GPL-3.0-or-later`; see [LICENSE](LICENSE). The third-party components below retain their own licenses and copyright notices. NotePress's license does not replace or change those terms.

The Obsidian build appends original license texts for the runtime packages identified in its bundle, including KaTeX assets. The exact JavaScript dependency versions are in `package-lock.json`. The PHP section records every runtime package in the WordPress ZIP, whose original license files and corresponding PHP source are included.

| Component | Locked version | Use | Upstream license |
| --- | --- | --- | --- |
| markdown-it | 15.0.3 | Markdown parsing/rendering in the Obsidian bundle | MIT |
| KaTeX | 0.19.1 | Formula rendering, bundled CSS and offline fonts | MIT |
| esbuild | 0.28.2 | Development/build tool, not shipped as a runtime dependency | MIT |

## KaTeX bundled fonts

Copyright (c) 2009-2010, Design Science, Inc. (<www.mathjax.org>).

Copyright (c) 2014-2018 Khan Academy (<www.khanacademy.org>).

Reserved Font Names: KaTeX_AMS, KaTeX_Caligraphic, KaTeX_Fraktur,
KaTeX_Main, KaTeX_Math, KaTeX_SansSerif, KaTeX_Script, KaTeX_Size1,
KaTeX_Size2, KaTeX_Size3, KaTeX_Size4, and KaTeX_Typewriter.

SIL OPEN FONT LICENSE Version 1.1 - 26 February 2007

PREAMBLE

The goals of the Open Font License (OFL) are to stimulate worldwide
development of collaborative font projects, to support the font creation
efforts of academic and linguistic communities, and to provide a free and
open framework in which fonts may be shared and improved in partnership
with others.

The OFL allows the licensed fonts to be used, studied, modified and
redistributed freely as long as they are not sold by themselves. The
fonts, including any derivative works, can be bundled, embedded,
redistributed and/or sold with any software provided that any reserved
names are not used by derivative works. The fonts and derivatives,
however, cannot be released under any other type of license. The
requirement for fonts to remain under this license does not apply
to any document created using the fonts or their derivatives.

DEFINITIONS

"Font Software" refers to the set of files released by the Copyright
Holder(s) under this license and clearly marked as such. This may
include source files, build scripts and documentation.

"Reserved Font Name" refers to any names specified as such after the
copyright statement(s).

"Original Version" refers to the collection of Font Software components as
distributed by the Copyright Holder(s).

"Modified Version" refers to any derivative made by adding to, deleting,
or substituting -- in part or in whole -- any of the components of the
Original Version, by changing formats or by porting the Font Software to a
new environment.

"Author" refers to any designer, engineer, programmer, technical
writer or other person who contributed to the Font Software.

PERMISSION & CONDITIONS

Permission is hereby granted, free of charge, to any person obtaining
a copy of the Font Software, to use, study, copy, merge, embed, modify,
redistribute, and sell modified and unmodified copies of the Font
Software, subject to the following conditions:

1) Neither the Font Software nor any of its individual components,
in Original or Modified Versions, may be sold by itself.

2) Original or Modified Versions of the Font Software may be bundled,
redistributed and/or sold with any software, provided that each copy
contains the above copyright notice and this license. These can be
included either as stand-alone text files, human-readable headers or
in the appropriate machine-readable metadata fields within text or
binary files as long as those fields can be easily viewed by the user.

3) No Modified Version of the Font Software may use the Reserved Font
Name(s) unless explicit written permission is granted by the corresponding
Copyright Holder. This restriction only applies to the primary font name as
presented to the users.

4) The name(s) of the Copyright Holder(s) or the Author(s) of the Font
Software shall not be used to promote, endorse or advertise any
Modified Version, except to acknowledge the contribution(s) of the
Copyright Holder(s) and the Author(s) or with their explicit written
permission.

5) The Font Software, modified or unmodified, in part or in whole,
must be distributed entirely under this license, and must not be
distributed under any other license. The requirement for fonts to
remain under this license does not apply to any document created
using the Font Software.

TERMINATION

This license becomes null and void if any of the above conditions are
not met.

DISCLAIMER

THE FONT SOFTWARE IS PROVIDED "AS IS", WITHOUT WARRANTY OF ANY KIND,
EXPRESS OR IMPLIED, INCLUDING BUT NOT LIMITED TO ANY WARRANTIES OF
MERCHANTABILITY, FITNESS FOR A PARTICULAR PURPOSE AND NONINFRINGEMENT
OF COPYRIGHT, PATENT, TRADEMARK, OR OTHER RIGHT. IN NO EVENT SHALL THE
COPYRIGHT HOLDER BE LIABLE FOR ANY CLAIM, DAMAGES OR OTHER LIABILITY,
INCLUDING ANY GENERAL, SPECIAL, INDIRECT, INCIDENTAL, OR CONSEQUENTIAL
DAMAGES, WHETHER IN AN ACTION OF CONTRACT, TORT OR OTHERWISE, ARISING
FROM, OUT OF THE USE OR INABILITY TO USE THE FONT SOFTWARE OR FROM
OTHER DEALINGS IN THE FONT SOFTWARE.

## WordPress PHP runtime

The WordPress package includes the following locked runtime sources. Exact source
references and SHA-256 hashes of every file are in `wordpress/dependencies.lock.json`;
Composer resolution is preserved in `wordpress/composer.lock`. The install ZIP includes
both locks, this notice, all source files and the original license files listed below.
Authors do not install Composer or download dependencies at runtime.

| Component | Locked version/reference | License and included notice |
| --- | --- | --- |
| league/commonmark | 2.10.3 / `6efbd9c472b91db0a3350fcd601c8332c2382e1f` | BSD-3-Clause; `vendor/league/commonmark/LICENSE` |
| league/config | v1.2.0 / `754b3604fb2984c71f4af4a9cbe7b57f346ec1f3` | BSD-3-Clause; `vendor/league/config/LICENSE.md` |
| dflydev/dot-access-data | v3.0.3 / `a23a2bf4f31d3518f3ecb38660c95715dfead60f` | MIT; `vendor/dflydev/dot-access-data/LICENSE` |
| nette/schema | v1.3.6 / `c54350438cd6914616f790a49cb424605f421562` | BSD-3-Clause option; `vendor/nette/schema/license.md` |
| nette/utils | v4.1.5 / `b043439dbdf954e6c28b5ea7e34b0100f83165e0` | BSD-3-Clause option; `vendor/nette/utils/license.md` |
| psr/event-dispatcher | 1.0.0 / `dbefd12671e8a14ec7f180cab83036ed26714bb0` | MIT; `vendor/psr/event-dispatcher/LICENSE` |
| symfony/deprecation-contracts | v3.7.1 / `f3202fa1b5097b0af062dc978b32ecf63404e31d` | MIT; `vendor/symfony/deprecation-contracts/LICENSE` |
| symfony/polyfill-php80 | v1.43.0 / `9c6a5d6b01ca51d486c813e9a9c0ed55f208bb74` | MIT; `vendor/symfony/polyfill-php80/LICENSE` |
| Composer autoloader support | Bundled generated autoloader and loader source | MIT; `vendor/composer/LICENSE` |
| Wikimedia Math WikiTexVC | `d3b5cf816368cb435a6fe3b1c7f899a87bf45c2f`, `src/WikiTexVC` only | GPL-2.0-or-later; `wikitexvc/COPYING` |
| Embedded mhchem parser | Upstream WikiTexVC copy of mhchemParser.ts 4.2.2 | Apache-2.0; `wikitexvc/Mhchem/LICENSE.mhchemParser-ts.txt` |
| MathML schema included with WikiTexVC | Unmodified `wikitexvc/mathml4-core.rng`; Copyright 1998-2024 W3C (MIT, ERCIM, Keio, Beihang) | W3C Software Notice and License, 2002 version; full notice below |

Package paths in this table are relative to the installed `notepress/` directory.
Upstream source locations and references for Composer packages are retained in the
locks. WikiTexVC comes from
`https://github.com/wikimedia/mediawiki-extensions-Math` at the pinned commit.
The WikiTexVC subtree and Composer library sources are unmodified; only Composer's
generated root package identity and autoloader identifier use NotePress metadata.
No MediaWiki application, site modules or private integration code is included.

## W3C Software Notice and License (2002)

Applies to `wikitexvc/mathml4-core.rng`, unmodified from the pinned upstream
source. Original copyright: Copyright 1998-2024 W3C (MIT, ERCIM, Keio, Beihang).
License source: https://www.w3.org/Consortium/Legal/2002/copyright-software-20021231

This work (and included software, documentation such as READMEs, or other related
items) is being provided by the copyright holders under the following license.

By obtaining, using and/or copying this work, you (the licensee) agree that you
have read, understood, and will comply with the following terms and conditions.

Permission to copy, modify, and distribute this software and its documentation,
with or without modification, for any purpose and without fee or royalty is hereby
granted, provided that you include the following on ALL copies of the software and
documentation or portions thereof, including modifications:

1. The full text of this NOTICE in a location viewable to users of the redistributed
   or derivative work.
2. Any pre-existing intellectual property disclaimers, notices, or terms and
   conditions. If none exist, the W3C Software Short Notice should be included
   (hypertext is preferred, text is permitted) within the body of any redistributed
   or derivative code.
3. Notice of any changes or modifications to the files, including the date changes
   were made. (We recommend you provide URIs to the location from which the code is
   derived.)

THIS SOFTWARE AND DOCUMENTATION IS PROVIDED "AS IS," AND COPYRIGHT HOLDERS MAKE NO
REPRESENTATIONS OR WARRANTIES, EXPRESS OR IMPLIED, INCLUDING BUT NOT LIMITED TO,
WARRANTIES OF MERCHANTABILITY OR FITNESS FOR ANY PARTICULAR PURPOSE OR THAT THE USE
OF THE SOFTWARE OR DOCUMENTATION WILL NOT INFRINGE ANY THIRD PARTY PATENTS,
COPYRIGHTS, TRADEMARKS OR OTHER RIGHTS.

COPYRIGHT HOLDERS WILL NOT BE LIABLE FOR ANY DIRECT, INDIRECT, SPECIAL OR
CONSEQUENTIAL DAMAGES ARISING OUT OF ANY USE OF THE SOFTWARE OR DOCUMENTATION.

The name and trademarks of copyright holders may NOT be used in advertising or
publicity pertaining to the software without specific, written prior permission.
Title to copyright in this software and any associated documentation will at all
times remain with copyright holders.

## markdown-it

Source: `node_modules/markdown-it/LICENSE`.

```text
Copyright (c) 2014 Vitaly Puzrin, Alex Kocharin.

Permission is hereby granted, free of charge, to any person
obtaining a copy of this software and associated documentation
files (the "Software"), to deal in the Software without
restriction, including without limitation the rights to use,
copy, modify, merge, publish, distribute, sublicense, and/or sell
copies of the Software, and to permit persons to whom the
Software is furnished to do so, subject to the following
conditions:

The above copyright notice and this permission notice shall be
included in all copies or substantial portions of the Software.

THE SOFTWARE IS PROVIDED "AS IS", WITHOUT WARRANTY OF ANY KIND,
EXPRESS OR IMPLIED, INCLUDING BUT NOT LIMITED TO THE WARRANTIES
OF MERCHANTABILITY, FITNESS FOR A PARTICULAR PURPOSE AND
NONINFRINGEMENT. IN NO EVENT SHALL THE AUTHORS OR COPYRIGHT
HOLDERS BE LIABLE FOR ANY CLAIM, DAMAGES OR OTHER LIABILITY,
WHETHER IN AN ACTION OF CONTRACT, TORT OR OTHERWISE, ARISING
FROM, OUT OF OR IN CONNECTION WITH THE SOFTWARE OR THE USE OR
OTHER DEALINGS IN THE SOFTWARE.
```

## KaTeX

Source: `node_modules/katex/LICENSE`.

```text
The MIT License (MIT)

Copyright (c) 2013-2020 Khan Academy and other contributors

Permission is hereby granted, free of charge, to any person obtaining a copy
of this software and associated documentation files (the "Software"), to deal
in the Software without restriction, including without limitation the rights
to use, copy, modify, merge, publish, distribute, sublicense, and/or sell
copies of the Software, and to permit persons to whom the Software is
furnished to do so, subject to the following conditions:

The above copyright notice and this permission notice shall be included in all
copies or substantial portions of the Software.

THE SOFTWARE IS PROVIDED "AS IS", WITHOUT WARRANTY OF ANY KIND, EXPRESS OR
IMPLIED, INCLUDING BUT NOT LIMITED TO THE WARRANTIES OF MERCHANTABILITY,
FITNESS FOR A PARTICULAR PURPOSE AND NONINFRINGEMENT. IN NO EVENT SHALL THE
AUTHORS OR COPYRIGHT HOLDERS BE LIABLE FOR ANY CLAIM, DAMAGES OR OTHER
LIABILITY, WHETHER IN AN ACTION OF CONTRACT, TORT OR OTHERWISE, ARISING FROM,
OUT OF OR IN CONNECTION WITH THE SOFTWARE OR THE USE OR OTHER DEALINGS IN THE
SOFTWARE.
```

## esbuild

Source: `node_modules/esbuild/LICENSE.md`.

```text
MIT License

Copyright (c) 2020 Evan Wallace

Permission is hereby granted, free of charge, to any person obtaining a copy
of this software and associated documentation files (the "Software"), to deal
in the Software without restriction, including without limitation the rights
to use, copy, modify, merge, publish, distribute, sublicense, and/or sell
copies of the Software, and to permit persons to whom the Software is
furnished to do so, subject to the following conditions:

The above copyright notice and this permission notice shall be included in all
copies or substantial portions of the Software.

THE SOFTWARE IS PROVIDED "AS IS", WITHOUT WARRANTY OF ANY KIND, EXPRESS OR
IMPLIED, INCLUDING BUT NOT LIMITED TO THE WARRANTIES OF MERCHANTABILITY,
FITNESS FOR A PARTICULAR PURPOSE AND NONINFRINGEMENT. IN NO EVENT SHALL THE
AUTHORS OR COPYRIGHT HOLDERS BE LIABLE FOR ANY CLAIM, DAMAGES OR OTHER
LIABILITY, WHETHER IN AN ACTION OF CONTRACT, TORT OR OTHERWISE, ARISING FROM,
OUT OF OR IN CONNECTION WITH THE SOFTWARE OR THE USE OR OTHER DEALINGS IN THE
SOFTWARE.
```
