<?php

namespace App\Shipments;

use App\Models\AuditEntry;
use App\Models\Shipment;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Deletes a shipment for good: its row, its status history, its stored waybills, audited. Any shipment can go,
 * whatever its state or source (owner decision, 2026-12-20: self-hosted, the owner has full control). The courier is
 * not told: a live booking stays with the courier, and Ventaship stops following it. Rows that point at the shipment
 * (outgoing webhook events, courier webhook receipts, an LBC tracking number) keep their own history with the link
 * cleared by the database.
 */
class ShipmentDeleter
{
    /** False when the shipment was already gone. */
    public function delete(Shipment $shipment, string $adminId, ?string $ip): bool
    {
        $paths = [];
        $deleted = DB::transaction(function () use ($shipment, $adminId, $ip, &$paths) {
            $s = Shipment::query()->whereKey($shipment->getKey())->lockForUpdate()->first();
            if ($s === null) {
                return false;
            }

            $paths = $s->labels()->pluck('path')->all();
            $s->events()->delete();
            $s->labels()->delete();
            $s->delete();

            AuditEntry::query()->create([
                'actor_type' => 'admin',
                'actor_id' => $adminId,
                'ip' => $ip,
                'action' => 'shipment.deleted',
                'subject_type' => 'shipment',
                'subject_id' => $s->public_id,
                'changes' => ['courier_ref' => $s->courier_ref, 'state' => $s->state],
                'created_at' => now(),
            ]);

            return true;
        });

        // Stored waybill files go once the rows are gone; a missing file is fine.
        if ($deleted) {
            Storage::disk('local')->delete($paths);
        }

        return $deleted;
    }
}
