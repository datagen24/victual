<?php

namespace Victual\Services\Labels;

use Victual\Services\ApiKeyService;
use Victual\Services\DatabaseService;

class LabelWorkerAuthorization extends LabelService
{
    public const ROUTE_KEY_TYPES = [
     'labels-pair' => [], 'labels-rotate' => [ApiKeyService::API_KEY_TYPE_LABEL_WORKER],
     'labels-register' => [ApiKeyService::API_KEY_TYPE_LABEL_WORKER],
     'labels-claim' => [ApiKeyService::API_KEY_TYPE_LABEL_WORKER],
     'labels-heartbeat' => [ApiKeyService::API_KEY_TYPE_LABEL_WORKER],
     'labels-sent' => [ApiKeyService::API_KEY_TYPE_LABEL_WORKER],
     'labels-result' => [ApiKeyService::API_KEY_TYPE_LABEL_WORKER],
     'labels-evidence' => [ApiKeyService::API_KEY_TYPE_LABEL_WORKER,ApiKeyService::API_KEY_TYPE_LABEL_VERIFIER],
     'labels-status' => [ApiKeyService::API_KEY_TYPE_LABEL_WORKER],
     // The worker fetches the bytes it was handed a manifest for. It never receives them
     // inline, and it never reaches an artifact belonging to a job it is not printing.
     'labels-artifact-bytes' => [ApiKeyService::API_KEY_TYPE_LABEL_WORKER],
     // Renderer routes. A renderer key is refused on every worker route above, which is what
     // makes "may not claim a print attempt" a property of the credential rather than a rule
     // the renderer is trusted to follow.
     'labels-render-claim' => [ApiKeyService::API_KEY_TYPE_LABEL_RENDERER],
     'labels-render-result' => [ApiKeyService::API_KEY_TYPE_LABEL_RENDERER],
     'labels-render-invalid' => [ApiKeyService::API_KEY_TYPE_LABEL_RENDERER],
     'labels-render-failed' => [ApiKeyService::API_KEY_TYPE_LABEL_RENDERER],
     'labels-asset-bytes' => [ApiKeyService::API_KEY_TYPE_LABEL_RENDERER]
    ];

    // A key type limits the routes a static key can reach. Both credential paths
    // also need the operation in the service's pinned version.
    public const ROUTE_LEAVES = [
        'labels-register' => 'LABEL_WORKER_REGISTER',
        'labels-claim' => 'LABEL_ATTEMPTS_CLAIM',
        'labels-heartbeat' => 'LABEL_ATTEMPTS_HEARTBEAT',
        'labels-sent' => 'LABEL_ATTEMPTS_REPORT',
        'labels-result' => 'LABEL_ATTEMPTS_REPORT',
        'labels-evidence' => 'LABEL_ATTEMPT_EVIDENCE_REPORT',
        'labels-status' => 'LABEL_PRINTER_STATUS_REPORT',
        'labels-artifact-bytes' => 'LABEL_ARTIFACT_BYTES_READ',
        'labels-render-claim' => 'LABEL_RENDER_REQUESTS_CLAIM',
        'labels-render-result' => 'LABEL_RENDER_RESULTS_ATTACH',
        'labels-render-invalid' => 'LABEL_RENDER_FAILURES_REPORT',
        'labels-render-failed' => 'LABEL_RENDER_FAILURES_REPORT',
        'labels-asset-bytes' => 'LABEL_ASSET_BYTES_READ'
    ];

    public static function Allows(string $route, array $leaves): bool
    {
        return isset(self::ROUTE_LEAVES[$route]) && in_array(self::ROUTE_LEAVES[$route], $leaves, true);
    }

    public function Authorize(string $route, int $workerId, ?int $targetId = null): void
    {
        if (!isset(self::ROUTE_KEY_TYPES[$route]) || $route === 'labels-pair') {
            $this->Refuse('route', 'forbidden', 'Not a worker operation');
        }
        // The pin may have changed since authentication. Use the newly established
        // transaction's ceiling before acting, in addition to the ingress check.
        $principal = DatabaseService::GetInstance()->GetPrincipal();
        if ($principal !== null && ($principal->ActsForAUser()
            || !$this->Query('SELECT victual_auth.holds(?)', [self::ROUTE_LEAVES[$route] ?? null])->fetchColumn())) {
            $this->Refuse('route', 'forbidden', 'The service package does not allow this operation');
        }
        if (!$this->Query('SELECT id FROM label_workers WHERE id=? AND active=1', [$workerId])->fetchColumn()) {
            $this->Refuse('worker', 'unauthorized', 'Worker is inactive');
        }
        if (in_array($route, ['labels-heartbeat','labels-sent','labels-result','labels-evidence'], true)) {
            if (!$this->Query('SELECT id FROM print_attempts WHERE id=? AND worker_id=?', [$targetId,$workerId])->fetchColumn()) {
                $this->Refuse('attempt_id', 'forbidden', 'Attempt is not owned by this worker');
            }
        }
        if ($route === 'labels-status' && !$this->Query('SELECT id FROM label_printers WHERE id=? AND worker_id=?', [$targetId,$workerId])->fetchColumn()) {
            $this->Refuse('printer_id','forbidden','Printer is not assigned to this worker');
        }
        if ($route === 'labels-artifact-bytes') {
            // Authorization follows the owning job and attempt, never the digest. Two jobs
            // may legitimately point at the same bytes, and holding one of them is not a
            // reason to be handed the other's.
            $owned = $this->Query('SELECT 1 FROM print_jobs j JOIN print_attempts a ON a.id=j.current_attempt_id
                WHERE j.artifact_id=? AND a.worker_id=? AND a.ended_at IS NULL AND a.lease_expires_at>CURRENT_TIMESTAMP',
                [$targetId,$workerId])->fetchColumn();
            if (!$owned) {
                $this->Refuse('artifact_id','forbidden','No live attempt of this worker carries that artifact');
            }
        }
    }
}
