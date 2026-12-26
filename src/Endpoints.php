<?php

declare(strict_types=1);

namespace PdfGigi;

/**
 * Every API endpoint this library calls, one entry per operation. The test
 * sdks/js/test/contract.test.ts compares this table with the API contract, so a new
 * endpoint fails the tests until it is covered.
 */
final class Endpoints
{
    public const VERSION = '0.1.0';

    /** The live API. */
    public const DEFAULT_BASE_URL = 'https://api.pdfgigi.com';

    public const ALL = [
        'render' => 'POST /v1/render',
        'listFiles' => 'GET /v1/files',
        'getFile' => 'GET /v1/files/{id}',
        'deleteFile' => 'DELETE /v1/files/{id}',
        'getAccount' => 'GET /v1/account',
        'listTemplates' => 'GET /v1/templates',
        'createTemplate' => 'POST /v1/templates',
        'getTemplate' => 'GET /v1/templates/{id}',
        'createShare' => 'POST /v1/shares',
        'listShares' => 'GET /v1/shares',
        'getShare' => 'GET /v1/shares/{id}',
        'revokeShare' => 'DELETE /v1/shares/{id}',
        'replaceShareFile' => 'POST /v1/shares/{id}/file',
        'resendShare' => 'POST /v1/shares/{id}/resend',
        'createApproval' => 'POST /v1/approvals',
        'listApprovals' => 'GET /v1/approvals',
        'getApproval' => 'GET /v1/approvals/{id}',
        'cancelApproval' => 'DELETE /v1/approvals/{id}',
        'downloadApprovalCopy' => 'GET /v1/approvals/{id}/copy',
        'resendApproval' => 'POST /v1/approvals/{id}/resend',
        'createDocumentRequest' => 'POST /v1/requests',
        'listDocumentRequests' => 'GET /v1/requests',
        'getDocumentRequest' => 'GET /v1/requests/{id}',
        'cancelDocumentRequest' => 'DELETE /v1/requests/{id}',
        'resendDocumentRequest' => 'POST /v1/requests/{id}/resend',
    ];
}
