# Notices

Calendify Core
Copyright © 2026 Yoveno GmbH and contributors

Licensed under the Mozilla Public License 2.0 (MPL-2.0). See [LICENSE](LICENSE).

Unless otherwise noted, this license covers the first-party source code, configuration, schemas, tests, examples and
documentation in this package. The following notice applies to those files, including files without an individual
license header:

> This Source Code Form is subject to the terms of the Mozilla Public
> License, v. 2.0. If a copy of the MPL was not distributed with this
> file, You can obtain one at https://mozilla.org/MPL/2.0/.

## Trademarks

Calendify is a registered trademark of Yoveno GmbH. The Calendify logo belongs to
Yoveno GmbH. The software license does not grant rights to the name or the logo. 
See the [name and logo usage terms](BRANDING.md).

## Bundled third-party material

`resources/security/ncsc-common-breached.sha256` is derived from the list `100k-most-used-passwords-NCSC.txt` of
[SecLists](https://github.com/danielmiessler/SecLists), licensed under the MIT License. The file contains only SHA-256
hashes of lower-case entries. [ncsc-common-breached.source.json](resources/security/ncsc-common-breached.source.json)
records the source revision and the transformation. [SecLists-LICENSE.txt](resources/security/SecLists-LICENSE.txt)
keeps the upstream license notice.

## Dependencies

This package does not include a vendor directory. Composer installs the dependencies, and each dependency keeps its own
license. Run `composer licenses` in your installation to list them.
