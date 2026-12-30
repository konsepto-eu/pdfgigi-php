# Changelog

## 0.2.0 (2026-12-31)

`createShare` takes `verifyRecipient`: on paid plans only the `sendTo` address can open the link, after a one-time code we e-mail to it.

## 0.1.1 (2026-12-27)

No more `curl_close()` deprecation notice on PHP 8.5. The call has had no effect since PHP 8.0, so nothing else changes.

## 0.1.0 (2026-12-26)

First version: every endpoint of the PDFGigi API (render, files, account, templates, PDF links, approvals, document requests), typed errors, safe retries and webhook signature checks.
