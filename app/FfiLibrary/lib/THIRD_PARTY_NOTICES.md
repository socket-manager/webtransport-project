# Third-Party Notices

This distribution includes prebuilt binaries (`quiche.dll` and `libquiche.so`) of Cloudflare quiche (v0.30.2), which statically links BoringSSL.

## Cloudflare quiche (v0.30.1)
- Copyright (C) 2018-2019, Cloudflare, Inc.
- License: BSD 2-Clause License (see `app/FfiLibrary/lib/LICENSE_quiche.txt`)
- Source: https://github.com

### Notice of Modification
The prebuilt binaries included in this distribution are custom builds containing an unofficial FFI extension (`quiche_h3_config_set_additional_settings`) for browser WebTransport compatibility. They are not official builds distributed or endorsed by Cloudflare, Inc.

## BoringSSL
- License: OpenSSL / SSLeay / ISC licenses (statically linked into the prebuilt quiche binaries)
- Source: https://googlesource.com
