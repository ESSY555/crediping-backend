<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\WhatsAppContactSyncRun;
use App\Models\WhatsAppSyncedContact;
use App\Services\AuditLogger;
use App\Services\WhatsAppContactSyncService;
use Illuminate\Http\Request;

class WhatsAppContactSyncController extends ApiController
{
    public function __construct(private WhatsAppContactSyncService $sync, private AuditLogger $audit)
    {
    }

    public function status()
    {
        return $this->successResponse('WhatsApp contact synchronization status retrieved.', $this->sync->status());
    }

    public function index(Request $request)
    {
        $contacts = $this->sync->listContacts([
            'search' => $request->string('search')->trim()->value(),
            'eligible_only' => $request->boolean('eligible_only'),
            'per_page' => $request->integer('per_page', 50),
        ]);

        $contacts->setCollection($contacts->getCollection()->map(fn (WhatsAppSyncedContact $contact) => $this->sync->presentContact($contact)));

        return $this->successResponse('WhatsApp contacts retrieved.', $contacts);
    }

    public function import(Request $request)
    {
        $validated = $request->validate([
            'contact_ids' => ['nullable', 'array'],
            'contact_ids.*' => ['integer'],
            'select_all_eligible' => ['sometimes', 'boolean'],
            'excluded_ids' => ['nullable', 'array'],
            'excluded_ids.*' => ['integer'],
        ]);

        $run = $this->sync->startImport($validated, $request->user()->id);
        $this->audit->log('customer.whatsapp_contacts_imported', $run, null, null, $run->only(
            'imported_count', 'skipped_existing_count', 'excluded_count', 'failed_count', 'status'
        ));

        $message = $run->status === WhatsAppContactSyncRun::STATUS_COMPLETED && $run->imported_count === 0
            ? 'No new contacts found.'
            : 'WhatsApp contact import started.';

        return $this->successResponse($message, $run, 202);
    }

    public function exclude(Request $request)
    {
        $validated = $request->validate([
            'contact_ids' => ['nullable', 'array'],
            'contact_ids.*' => ['integer'],
            'select_all_eligible' => ['sometimes', 'boolean'],
        ]);

        $updated = $this->sync->exclude($validated);

        return $this->successResponse('Selected contacts will be skipped.', ['excluded' => $updated]);
    }

    public function runs()
    {
        $runs = WhatsAppContactSyncRun::query()->latest('id')->paginate(20);

        return $this->successResponse('WhatsApp contact synchronization history retrieved.', $runs);
    }

    public function showRun(int $run)
    {
        $run = WhatsAppContactSyncRun::query()->findOrFail($run);

        return $this->successResponse('WhatsApp contact synchronization run retrieved.', $run);
    }

    public function retry(int $run)
    {
        $run = WhatsAppContactSyncRun::query()->findOrFail($run);
        $run = $this->sync->retryFailed($run);

        return $this->successResponse('Failed contacts queued for retry.', $run);
    }
}
