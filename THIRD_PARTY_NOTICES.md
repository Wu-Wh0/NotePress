# Third-party notices

NotePress is licensed under `GPL-3.0-or-later`; see [LICENSE](LICENSE). The third-party components below retain their own licenses and copyright notices. NotePress's license does not replace or change those terms.

The JavaScript section records direct dependencies at the versions in `package-lock.json`; its notices do not yet inventory the complete Obsidian bundle. The PHP section records every runtime package in the WordPress ZIP, whose original license files and corresponding PHP source are included. Before distributing a new package, review everything actually included and preserve all required notices.

| Component | Locked version | Use | Upstream license |
| --- | --- | --- | --- |
| markdown-it | 15.0.3 | Markdown parsing/rendering in the Obsidian bundle | MIT |
| KaTeX | 0.19.1 | Formula rendering, bundled CSS and offline fonts | MIT |
| esbuild | 0.28.2 | Development/build tool, not shipped as a runtime dependency | MIT |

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
