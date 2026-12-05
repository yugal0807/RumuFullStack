<?php

namespace App\Jobs;

use App\Models\Lead;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Throwable;

class SendQualifiedWelcome implements ShouldQueue
{
    use Queueable;

    public function __construct(public int $leadId) {}

    public function handle(): void
    {
        $event = DB::table('flat_enquiry_events')->where('kind', 'twilio_welcome')->where('source_id', $this->leadId);
        if (!(clone $event)->where('state', 'pending')->update(['state' => 'processing', 'updated_at' => now()])) {
            return;
        }
        try {
            $lead = Lead::find($this->leadId);
            if (!$lead || !$lead->flatEnquiryEnterpriseId()
                || !in_array('qualified', [$lead->status, $lead->enterprise_stage], true)
                || data_get($lead->custom_fields, 'whatsapp_opt_in') !== true) {
                $event->update(['state' => 'skipped', 'updated_at' => now()]);
                return;
            }
            $phone = preg_replace('/[\s()+-]/', '', (string) $lead->phone);
            if (preg_match('/^[6-9]\d{9}$/', $phone)) {
                $phone = '91'.$phone;
            }
            $url = config('flat_enquiries.qualified_webhook');
            if (!preg_match('/^[1-9]\d{7,14}$/', $phone) || !str_starts_with((string) $url, 'https://') || !config('flat_enquiries.token')) {
                throw new \RuntimeException('Check lead phone and qualified webhook configuration.');
            }
            $response = Http::withoutRedirecting()->withToken(config('flat_enquiries.token'))->timeout(25)
                ->post($url, ['phone' => '+'.$phone])->throw();
            $sid = $response->json('sid');
            if (!is_string($sid) || !preg_match('/^SM[0-9a-f]{32}$/i', $sid)) {
                throw new \RuntimeException('Missing Twilio message receipt.');
            }
            $event->update(['state' => 'accepted', 'provider_id' => $sid, 'updated_at' => now()]);
        } catch (Throwable $error) {
            $event->update(['state' => 'review', 'updated_at' => now()]);
            throw $error;
        }
    }
}
