<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * 通用會員通知信(#11)。事件內容以 heading + 多行文字組成,共用一個版型。
 * 由 SendMemberNotification job 寄送(非同步)。
 */
class MemberNotificationMail extends Mailable
{
    use Queueable, SerializesModels;

    /**
     * @param  list<string>  $lines  信件內文逐行(第一行當引言,其餘條列)
     */
    public function __construct(
        public string $subjectLine,
        public array $lines,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: $this->subjectLine);
    }

    public function content(): Content
    {
        return new Content(
            markdown: 'emails.member-notification',
            with: ['heading' => $this->subjectLine, 'lines' => $this->lines],
        );
    }
}
