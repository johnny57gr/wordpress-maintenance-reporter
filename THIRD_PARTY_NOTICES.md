# Third-party notices

## ZipStream-PHP 3.1.2

- Package: `maennchen/zipstream-php`
- Upstream: <https://github.com/maennchen/ZipStream-PHP/tree/3.1.2>
- License: MIT (Expat); [bundled original license and copyright notices](src/Vendor/ZipStream/LICENSE).
- Provenance and source archive SHA-256: [UPSTREAM.json](src/Vendor/ZipStream/UPSTREAM.json).
- Local modifications: private namespace prefix and a 1 MiB file-read block.
- Plugin use: streaming file entries; no directory ZIP entries. See the upstream
  directory-entry offset limitation recorded in `UPSTREAM.json`.

The MIT license permits redistribution and modification when its copyright and
permission notice are retained. It is compatible with distributing this project
under GPL-2.0-or-later; the bundled dependency remains MIT-licensed. See the
[FSF license list](https://www.gnu.org/licenses/license-list.html#Expat) and the
[upstream license](https://github.com/maennchen/ZipStream-PHP/blob/3.1.2/LICENSE).

No Composer vendor tree or additional third-party runtime library is shipped.
PHP extensions and WordPress are runtime prerequisites, not bundled copies.
The offline restore helper uses only the Python standard library. The plugin
does not bundle the optional PSR-7 interface used by an unused upstream method.

## Project assets

The original SVG, CSS and JavaScript are included with the project under the
license stated in [NOTICE](NOTICE). WordPress-provided icons/fonts are loaded
from WordPress, not copied into this repository. No third-party font or image
binary is included. Trademark rights are separate from the software license.
