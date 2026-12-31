<?php

namespace Modules\CustomerPortalApi\Http\Controllers\Api\V1;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Modules\CustomerPortalApi\Http\Resources\SupportCaseResource;
use Modules\CustomerPortalApi\Models\PortalFile;
use Modules\CustomerPortalApi\Http\Resources\ShipmentResource;
use Modules\Cargo\Entities\Shipment;
use Modules\Cargo\Entities\Support as SupportCase;

class SupportController extends PortalController
{
    public function index(Request $request)
    {
        $user = $this->customerContext->user();
        $cases = SupportCase::where('user_id', $user->id)
            ->orderByDesc('created_at')
            ->limit(100)
            ->get();

        return $this->success($request, $cases->map(function ($case) use ($request) {
            return (new SupportCaseResource($case))->resolve($request);
        })->values()->all());
    }

    public function store(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'category' => ['required', 'string', 'max:80'],
            'subject' => ['required', 'string', 'max:255'],
            'detail' => ['required', 'string', 'max:10000'],
            'shipmentNumber' => ['required_if:category,local-delivery', 'nullable', 'string', 'max:255'],
            'attachmentFileId' => ['sometimes', 'nullable', 'uuid'],
        ]);

        if ($validator->fails()) {
            return $this->problem($request, 'VALIDATION_FAILED', 'Please correct the highlighted fields.', 422, $validator->errors()->toArray());
        }

        $user = $this->customerContext->user();
        $attachmentFileId = $request->input('attachmentFileId');
        if ($attachmentFileId) {
            $attachment = PortalFile::where('file_id', $attachmentFileId)
                ->where('client_id', $this->customerContext->requireClient()->id)
                ->where('purpose', 'support-attachment')
                ->where('status', 'scan_pending')
                ->first();

            if (!$attachment) {
                return $this->problem($request, 'VALIDATION_FAILED', 'Please correct the highlighted fields.', 422, [
                    'attachmentFileId' => ['The selected attachment is unavailable.'],
                ]);
            }
        }

        if ($request->input('category') === 'local-delivery') {
            return DB::transaction(function () use ($request, $user, $attachmentFileId) {
                $owned = Shipment::where('client_id', $this->customerContext->requireClient()->id)
                    ->where('code', $request->input('shipmentNumber'))->limit(2)->lockForUpdate()->get();
                if ($owned->count() !== 1 || (string) $owned->first()->code !== $request->input('shipmentNumber')
                    || (new ShipmentResource($owned->first()))->resolve($request)['service'] !== 'local') {
                    return $this->problem($request, 'NOT_FOUND', 'Local shipment not found.', 404);
                }
                // The shipment lock serializes retries even when no case exists yet.
                $matches = SupportCase::where('user_id', $user->id)->where('category', 'local-delivery')
                    ->where('shipment_number', $request->input('shipmentNumber'))->whereIn('status', ['open', 'in_progress'])
                    ->where('subject', $request->input('subject'))->where('message', $request->input('detail'))
                    ->lockForUpdate()->get();
                foreach ($matches as $case) {
                    if ($case->subject === $request->input('subject') && $case->message === $request->input('detail')
                        && ($case->attachments[0] ?? null) === $attachmentFileId) {
                        return $this->success($request, (new SupportCaseResource($case))->resolve($request));
                    }
                }
                return $this->createCase($request, $user->id, $attachmentFileId);
            }, 3);
        }

        return $this->createCase($request, $user->id, $attachmentFileId);
    }

    private function createCase(Request $request, $userId, $attachmentFileId)
    {
        $case = new SupportCase();
        $case->user_id = $userId;
        $case->category = $request->input('category');
        $case->subject = $request->input('subject');
        $case->priority = 'normal';
        $case->message = $request->input('detail');
        $case->shipment_number = $request->input('shipmentNumber');
        $case->status = 'open';
        $case->attachments = $attachmentFileId ? [$attachmentFileId] : null;
        $case->save();

        return $this->success($request, (new SupportCaseResource($case))->resolve($request), 201);
    }

    public function show(Request $request, $case)
    {
        $model = SupportCase::where('user_id', $this->customerContext->user()->id)
            ->whereKey($case)
            ->first();
        if (!$model) {
            return $this->problem($request, 'NOT_FOUND', 'Support case not found.', 404);
        }

        return $this->success($request, (new SupportCaseResource($model))->resolve($request));
    }

    public function attachEvidence(Request $request, $case)
    {
        $validator = Validator::make($request->all(), [
            'fileId' => ['required', 'uuid'],
        ]);

        if ($validator->fails()) {
            return $this->problem($request, 'VALIDATION_FAILED', 'Please correct the highlighted fields.', 422, $validator->errors()->toArray());
        }

        $client = $this->customerContext->requireClient();
        $model = SupportCase::where('user_id', $this->customerContext->user()->id)
            ->whereKey($case)
            ->first();
        if (!$model) {
            return $this->problem($request, 'NOT_FOUND', 'Support case not found.', 404);
        }

        $fileId = $request->input('fileId');
        $attachment = PortalFile::where('file_id', $fileId)
            ->where('client_id', $client->id)
            ->where('purpose', 'support-attachment')
            ->where('status', 'scan_pending')
            ->first();

        if (!$attachment) {
            return $this->problem($request, 'VALIDATION_FAILED', 'Please correct the highlighted fields.', 422, [
                'fileId' => ['The selected evidence file is unavailable.'],
            ]);
        }

        $attachments = is_array($model->attachments) ? $model->attachments : [];
        if (!in_array($fileId, $attachments, true)) {
            $attachments[] = $fileId;
        }
        $model->attachments = array_values($attachments);
        $model->portal_revision = ((int) ($model->portal_revision ?: 1)) + 1;
        $model->save();

        return $this->success($request, (new SupportCaseResource($model->fresh()))->resolve($request));
    }
}
