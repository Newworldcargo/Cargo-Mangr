<?php

namespace App\Jobs;

use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\DB;
use Modules\Cargo\Entities\Shipment;
use Modules\Cargo\Services\Mobile\{DeliveryMatching, TeamUnavailable};
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

final class MatchLocalShipment implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 35;
    public int $backoff = 30;
    public int $timeout = 20;

    public function __construct(public int $requestId) {}

    private function finish(string $state): void
    {
        DB::table('mobile_match_requests')->where('id',$this->requestId)->where('state','waiting')
            ->update(['state'=>$state,'active_shipment'=>null,'updated_at'=>now()]);
    }

    public function handle(DeliveryMatching $matching): void
    {
        if (!app()->environment('staging')) return;
        $request = DB::table('mobile_match_requests')->where('state','waiting')->find($this->requestId);
        if (!$request) return;
        if ($request->expires_at <= now()->toDateTimeString()) {
            $this->finish('expired');
            return;
        }
        $actor = User::find($request->actor_id);
        $shipment = Shipment::find($request->shipment_id);
        if (!$actor?->verified || !$shipment || !DeliveryMatching::enabled($shipment->branch_id)) {
            $this->finish('review');
            return;
        }
        try {
            $matching->checkApproval($request,$actor,$shipment);
            if (!$shipment->paid && !(DeliveryMatching::riderTrip($shipment,$request->mass_g)
                && \Modules\Cargo\Services\Mobile\RiderFare::pending($shipment))) {
                $this->release(30);
                return;
            }
            $matching->offer($actor,$shipment,(int)$shipment->revision,$request->mass_g,$this->requestId);
        } catch (HttpExceptionInterface $error) {
            if ($error->getStatusCode() === 503 || $error instanceof TeamUnavailable) {
                $this->release(30);
                return;
            }
            $this->finish('review');
        }
    }

    public function failed(\Throwable $error): void
    {
        $this->finish('review');
    }
}
