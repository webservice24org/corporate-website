<?php

declare(strict_types=1);

namespace App\Services\Storefront;

use App\Models\BusinessNotificationDelivery;
use App\Models\SalesInvoice;
use App\Models\SalesOrder;
use App\Models\User;
use App\Models\WebsiteOrder;
use App\Services\Notifications\BusinessMessageSender;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

final class InvoiceChangeNotice
{
    /** Record the notice in the invoice transaction; transport only after commit. */
    public function record(User $actor, SalesOrder $order, SalesInvoice $invoice, string $event, ?string $note = null): void
    {
        $website = WebsiteOrder::query()->where('company_id', $order->company_id)
            ->where('sales_quotation_id', $order->sales_quotation_id)->first();
        $snapshot = $invoice->customer_snapshot ?? [];
        $email = $website ? $website->buyer_email : ($snapshot['email'] ?? null);
        $phone = $website ? $website->phone : ($snapshot['phone'] ?? null);
        $reference = $website ? ' (order '.$website->reference.')' : '';
        $message = 'Invoice '.$invoice->number.$reference.': '.match ($event) {
            'created' => 'draft created; not yet issued.',
            'updated' => 'draft updated; not yet issued.',
            'issued' => 'issued. Total '.$invoice->currency_code.' '.$invoice->grand_total.'.',
            default => 'status updated.',
        };
        if ($note !== null) {
            $message .= "\n".$note;
        }
        if ($event === 'issued' && $website) {
            $message .= ' View your invoice in your buyer dashboard.';
        }

        $id = DB::table('invoice_change_notices')->insertGetId([
            'invoice_id'=>$invoice->id, 'actor_id'=>$actor->id, 'note'=>$message,
            'email'=>$email, 'phone'=>$phone, 'created_at'=>now(), 'updated_at'=>now(),
        ]);
        DB::afterCommit(function () use ($id): void {
            try {
                $this->send((int)$id);
            } catch (Throwable $error) {
                Log::warning('Invoice notice transport could not complete.', ['notice_id'=>$id]);
            }
        });
    }

    public function send(int $id): void
    {
        $row = DB::table('invoice_change_notices')->find($id);
        if (!$row) return;
        foreach (['email','sms'] as $channel) {
            $field = $channel.'_status';
            if (DB::table('invoice_change_notices')->where('id',$id)->where($field,'pending')->update([$field=>'sending','updated_at'=>now()]) !== 1) {
                continue;
            }
            $recipient = $channel === 'email' ? $row->email : $row->phone;
            try {
                if (!$recipient) {
                    $status = 'blocked';
                } else {
                    // Reuse the same configured SMTP and SMS.NET.BD transport as business notifications.
                    $delivery = new BusinessNotificationDelivery([
                        'channel'=>$channel,'recipient'=>$recipient,
                        'subject'=>'Invoice notification','body'=>$row->note,
                    ]);
                    $result = app(BusinessMessageSender::class)->send($delivery);
                    $status = $result['status'];
                }
            } catch (Throwable $error) {
                $status = 'uncertain';
            }
            DB::table('invoice_change_notices')->where('id',$id)->update([$field=>$status,'updated_at'=>now()]);
        }
    }
}
