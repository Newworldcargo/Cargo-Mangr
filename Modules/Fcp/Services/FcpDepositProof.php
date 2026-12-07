<?php

namespace Modules\Fcp\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

final class FcpDepositProof
{
    public const METHODS = ['atm_deposit', 'office_cash'];
    private const MAX_BYTES = 3 * 1024 * 1024;
    private const EXTENSIONS = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
        'application/pdf' => 'pdf',
    ];

    private function __construct(
        public readonly string $name,
        public readonly string $type,
        public readonly string $hash,
        private readonly string $content,
    ) {}

    public static function rules(): array
    {
        return [
            'deposit_proof' => ['sometimes', 'required', 'array:name,data'],
            'deposit_proof.name' => ['required_with:deposit_proof', 'string', 'max:255'],
            'deposit_proof.data' => ['required_with:deposit_proof', 'string', 'max:4194304'],
        ];
    }

    public static function fromUpload(array $upload): self
    {
        $content = base64_decode($upload['data'], true);
        if ($content === false || $content === '' || strlen($content) > self::MAX_BYTES) {
            throw ValidationException::withMessages(['deposit_proof' => 'Choose a deposit receipt up to 3 MB.']);
        }

        $type = (new \finfo(FILEINFO_MIME_TYPE))->buffer($content);
        if (!isset(self::EXTENSIONS[$type]) ||
            ($type !== 'application/pdf' && (@getimagesizefromstring($content)['mime'] ?? null) !== $type)) {
            throw ValidationException::withMessages(['deposit_proof' => 'Choose a valid PDF, JPG, PNG or WebP receipt.']);
        }

        $filename = basename(str_replace('\\', '/', $upload['name']));
        $filename = trim(preg_replace('/[[:cntrl:]]/', '', $filename));

        return new self($filename ?: 'Deposit receipt.'.self::EXTENSIONS[$type], $type, hash('sha256', $content), $content);
    }

    public function matches(object $record): bool
    {
        return $record->deposit_proof_name === $this->name && $record->deposit_proof_hash === $this->hash;
    }

    // The caller holds the request row lock until the attachment is saved.
    public function attachTo(object $record): void
    {
        $path = 'fcp/deposit-proofs/'.$record->client_id.'/'.Str::uuid();
        $disk = Storage::disk('local');
        if (!$disk->put($path, $this->content, ['visibility' => 'private'])) {
            throw new \RuntimeException('Could not store the deposit receipt.');
        }

        $fields = [
            'deposit_proof_path' => $path,
            'deposit_proof_name' => $this->name,
            'deposit_proof_type' => $this->type,
            'deposit_proof_hash' => $this->hash,
        ];

        try {
            DB::table('fcp_customer_requests')->where('id', $record->id)->update($fields + ['updated_at' => now()]);
        } catch (Throwable $exception) {
            $disk->delete($path);
            throw $exception;
        }

        foreach ($fields as $field => $value) {
            $record->{$field} = $value;
        }
    }

    public static function download(object $record)
    {
        $type = $record->deposit_proof_type;
        $disk = Storage::disk('local');
        abort_unless($record->deposit_proof_path && isset(self::EXTENSIONS[$type])
            && $disk->exists($record->deposit_proof_path), 404);

        return $disk->download(
            $record->deposit_proof_path,
            'deposit-proof-FCP-R-'.$record->id.'.'.self::EXTENSIONS[$type],
            ['Content-Type' => $type, 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']
        );
    }
}
