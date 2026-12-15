---
title: Remove unused TCPDF dependency
---
# Core
* Removed the unused dependency `tecnickcom/tcpdf` from `shopware/core`. Core merges documents with `setasign/tfpdf` since 6.6.6.0, and all TCPDF 6.x versions are affected by GHSA-w76r-cf73-c2vx. Extensions that use TCPDF have to require it themselves.
