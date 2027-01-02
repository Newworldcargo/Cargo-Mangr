<?php

namespace Modules\CustomerPortalApi\Http\Controllers\Api\V1;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Modules\CustomerPortalApi\Http\Resources\PortalFileResource;
use Modules\CustomerPortalApi\Models\PortalFile;

class FileController extends PortalController
{
    public function createIntent(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'fileName' => ['required', 'string', 'max:255'],
            'contentType' => ['required', 'string', 'max:150'],
            'sizeBytes' => ['required', 'integer', 'min:1', 'max:20971520'],
            'purpose' => ['required', 'in:shipment-evidence,support-attachment,proof-of-delivery,profile-photo'],
        ]);
        if ($validator->fails()) {
            return $this->problem($request, 'VALIDATION_FAILED', 'The file metadata is invalid.', 422, $validator->errors()->toArray());
        }

        $allowed = [
            'image/jpeg', 'image/png', 'image/webp', 'application/pdf',
        ];
        $mime = strtolower($request->input('contentType'));
        if (!in_array($mime, $allowed, true) || ($request->input('purpose') === 'profile-photo' && !str_starts_with($mime, 'image/'))) {
            return $this->problem($request, 'UNSUPPORTED_MEDIA_TYPE', 'This file type is not supported.', 415);
        }
        if ($request->input('purpose') === 'profile-photo' && $request->input('sizeBytes') > 5242880) {
            return $this->problem($request, 'PAYLOAD_TOO_LARGE', 'Profile photos must be 5 MB or smaller.', 413);
        }

        $client = $this->customerContext->requireClient();
        $fileId = (string) Str::uuid();
        $extension = ['image/jpeg'=>'jpg', 'image/png'=>'png', 'image/webp'=>'webp', 'application/pdf'=>'pdf'][$mime];
        $key = 'customer-portal/' . $client->id . '/' . $fileId . '/content.' . $extension;
        $diskName = config('filesystems.portal_disk', config('filesystems.default', 'local'));
        $disk = Storage::disk($diskName);
        $file = PortalFile::create([
            'file_id' => $fileId,
            'client_id' => $client->id,
            'purpose' => $request->input('purpose'),
            'storage_key' => $key,
            'original_name' => basename($request->input('fileName')),
            'content_type' => $mime,
            'size_bytes' => (int) $request->input('sizeBytes'),
            'status' => 'pending_upload',
            'expires_at' => now()->addMinutes(15),
            'revision' => 1,
        ]);

        if (!method_exists($disk, 'temporaryUploadUrl')) {
            return $this->success($request, [
                'fileId' => $fileId,
                'uploadUrl' => $request->getSchemeAndHttpHost() . '/api/v1/files/' . $fileId . '/content',
                'headers' => array_filter([
                    'Content-Type' => $file->content_type,
                    'X-CSRF-Token' => $request->header('X-CSRF-Token'),
                ]),
                'requiresPortalAuth' => true,
                'expiresAt' => $file->expires_at->toIso8601String(),
            ], 201);
        }

        try {
            $upload = $disk->temporaryUploadUrl($key, now()->addMinutes(15), [
                'ContentType' => $file->content_type,
            ]);
        } catch (\Throwable $exception) {
            $file->delete();
            return $this->problem($request, 'DEPENDENCY_UNAVAILABLE', 'File upload storage is temporarily unavailable.', 503, [], true);
        }

        return $this->success($request, [
            'fileId' => $fileId,
            'uploadUrl' => is_array($upload) ? ($upload['url'] ?? null) : $upload,
            'headers' => is_array($upload) ? ($upload['headers'] ?? []) : ['Content-Type' => $file->content_type],
            'requiresPortalAuth' => false,
            'expiresAt' => $file->expires_at->toIso8601String(),
        ], 201);
    }

    public function upload(Request $request, $fileId)
    {
        return DB::transaction(fn () => $this->uploadLocked($request, $fileId));
    }

    private function uploadLocked(Request $request, $fileId)
    {
        $file = PortalFile::where('file_id', $fileId)
            ->where('client_id', $this->customerContext->requireClient()->id)
            ->where('status', 'pending_upload')
            ->lockForUpdate()->first();
        if (!$file) return $this->problem($request, 'NOT_FOUND', 'File upload was not found.', 404);
        if ($file->expires_at->isPast()) return $this->problem($request, 'FILE_UPLOAD_EXPIRED', 'The upload intent has expired.', 409);
        if (strtolower((string) $request->header('Content-Type')) !== $file->content_type) {
            return $this->problem($request, 'UNSUPPORTED_MEDIA_TYPE', 'The file type does not match the upload intent.', 415);
        }

        $content = $request->getContent();
        if ($content === '' || strlen($content) !== (int) $file->size_bytes) {
            return $this->problem($request, 'VALIDATION_FAILED', 'The uploaded file does not match the upload intent.', 422);
        }

        $detected = (new \finfo(FILEINFO_MIME_TYPE))->buffer($content);
        if ($detected !== $file->content_type || (str_starts_with($detected, 'image/')
            && (@getimagesizefromstring($content)['mime'] ?? null) !== $detected)) {
            return $this->problem($request, 'UNSUPPORTED_MEDIA_TYPE', 'The file contents do not match the declared type.', 415);
        }
        $disk = Storage::disk(config('filesystems.portal_disk', config('filesystems.default', 'local')));
        if (!$disk->put($file->storage_key, $content)) {
            return $this->problem($request, 'DEPENDENCY_UNAVAILABLE', 'File storage is temporarily unavailable.', 503, [], true);
        }
        return response()->noContent();
    }

    public function complete(Request $request, $fileId)
    {
        return DB::transaction(fn () => $this->completeLocked($request, $fileId));
    }

    private function completeLocked(Request $request, $fileId)
    {
        $file = PortalFile::where('file_id', $fileId)
            ->where('client_id', $this->customerContext->requireClient()->id)
            ->lockForUpdate()->first();
        if (!$file) return $this->problem($request, 'NOT_FOUND', 'File not found.', 404);
        if ($file->status === 'scan_pending') {
            return $this->success($request, (new PortalFileResource($file))->resolve($request), 202);
        }
        if ($file->status !== 'pending_upload') {
            return $this->problem($request, 'INVALID_UPLOAD_STATE', 'Request a new upload intent.', 409);
        }
        if ($file->expires_at->isPast()) return $this->problem($request, 'FILE_UPLOAD_EXPIRED', 'The upload intent has expired.', 409);

        $diskName = config('filesystems.portal_disk', config('filesystems.default', 'local'));
        $disk = Storage::disk($diskName);
        if (!$disk->exists($file->storage_key)) {
            return $this->problem($request, 'FILE_NOT_UPLOADED', 'The upload could not be found.', 422);
        }
        $size = (int) $disk->size($file->storage_key);
        if ($size < $file->size_bytes) {
            return $this->problem($request, 'VALIDATION_FAILED', 'The uploaded file is incomplete.', 422);
        }
        if ($size > $file->size_bytes) {
            $file->status = 'rejected';
            $file->save();
            return $this->problem($request, 'PAYLOAD_TOO_LARGE', 'The uploaded file exceeds the declared size.', 413);
        }

        $file->status = 'scan_pending';
        $file->revision = ((int) ($file->revision ?: 1)) + 1;
        $file->save();
        return $this->success($request, (new PortalFileResource($file))->resolve($request), 202);
    }

    public function download(Request $request, $fileId)
    {
        $file = PortalFile::where('file_id', $fileId)
            ->where('client_id', $this->customerContext->requireClient()->id)
            ->where('status', 'scan_pending')
            ->first();
        if (!$file) return $this->problem($request, 'NOT_FOUND', 'File not found.', 404);

        $disk = Storage::disk(config('filesystems.portal_disk', config('filesystems.default', 'local')));
        if (!$disk->exists($file->storage_key)) {
            return $this->problem($request, 'NOT_FOUND', 'File content was not found.', 404);
        }

        $filename = str_replace(["\r", "\n", '"'], '', $file->original_name);

        return $disk->response($file->storage_key, $filename, [
            'Content-Type' => $file->content_type,
            'Cache-Control' => 'private, no-store',
            'Content-Disposition' => 'inline; filename="' . $filename . '"',
        ]);
    }
}
