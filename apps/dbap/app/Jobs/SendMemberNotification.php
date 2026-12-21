<?php

namespace App\Jobs;

use App\Mail\MemberNotificationMail;
use App\Models\NotificationLog;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * 非同步寄送會員通知(#11)。實際發信 + 落地 notification_logs(真實結果)。
 * 發信失敗只記 failed,不重試炸掉業務動作(通知非關鍵路徑)。
 */
class SendMemberNotification implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /**
     * @param  list<string>  $lines
     * @param  array<string, mixed>  $meta
     */
    public function __construct(
        public ?int $memberId,
        public string $email,
        public string $event,
        public string $subject,
        public array $lines,
        public array $meta = [],
    ) {}

    public function handle(): void
    {
        $status = 'sent';
        $error = null;

        try {
            Mail::to($this->email)->send(new MemberNotificationMail($this->subject, $this->lines));
        } catch (Throwable $e) {
            $status = 'failed';
            $error = $e->getMessage();
        }

        NotificationLog::create([
            'member_id' => $this->memberId,
            'email' => $this->email,
            'channel' => 'email',
            'event' => $this->event,
            'subject' => $this->subject,
            'status' => $status,
            'error' => $error,
            'meta' => $this->meta === [] ? null : $this->meta,
            'sent_at' => $status === 'sent' ? Carbon::now() : null,
        ]);
    }
}
