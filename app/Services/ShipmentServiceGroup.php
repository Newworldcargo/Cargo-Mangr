<?php

namespace App\Services;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;

final class ShipmentServiceGroup
{
    public const LABELS = [
        'local' => 'Local delivery',
        'international' => 'International shipping',
        'unclassified' => 'Unclassified',
    ];

    // Keep transaction cardinality and existing branch, cashier and refund scopes intact.
    // Legacy international cargo often has identical country IDs at both ends.
    private readonly string $sql;

    public function __construct()
    {
        // Fresh installations can lack the historical consignment link.
        $freightId = Schema::hasColumn('shipments', 'consignment_id') ? 's.consignment_id' : 'NULL';
        $this->sql = <<<SQL
        COALESCE((
            SELECT CASE
                WHEN b.status = 'accepted' AND b.client_id = s.client_id AND b.service IN ('local', 'intercity') THEN 'local'
                WHEN b.status = 'accepted' AND b.client_id = s.client_id AND b.service = 'import' THEN 'international'
                WHEN b.id IS NULL AND (s.booking_source IS NULL OR s.booking_source = '')
                     AND c.cargo_type IN ('air', 'sea') THEN 'international'
                ELSE 'unclassified'
            END
            FROM shipments s
            LEFT JOIN online_booking_requests b ON b.shipment_id = s.id
            LEFT JOIN consignments c ON c.id = {$freightId}
            WHERE s.id = %s.shipment_id
        ), 'unclassified')
        SQL;
    }

    public function transactionExpression(): string
    {
        return sprintf($this->sql, 'transxns');
    }

    public function receiptExpression(): string
    {
        return sprintf($this->sql, 'shipment_payment_receipts');
    }

    public static function fromRequest(Request $request): ?string
    {
        $validated = $request->validate([
            'shipment_service' => ['nullable', 'string', Rule::in(array_keys(self::LABELS))],
        ]);

        return $validated['shipment_service'] ?? null;
    }

    public function filter(Builder $query, ?string $service): Builder
    {
        return $service === null ? $query : $query->whereRaw($this->transactionExpression().' = ?', [$service]);
    }

    public function withGroup(Builder $query): Builder
    {
        return $query->select('transxns.*')->selectRaw($this->transactionExpression().' AS shipment_service');
    }
}
