<?php

namespace App\Console\Commands;

use App\AccountAnnouncements;
use App\OutboundMail;
use Illuminate\Console\Command;
use Illuminate\Mail\Message;
use Illuminate\Support\Facades\DB;
use Throwable;

class SendAccountAnnouncements extends Command
{
    protected $signature = 'asdig:send-account-announcements';

    protected $description = 'Send queued hosting account announcements in small batches';

    public function handle(): int
    {
        DB::table('account_announcement_attachments')->whereNull('account_announcement_id')
            ->where('expires_at', '<', now())->delete();
        DB::table('account_announcement_recipients')->where('status', 'sending')
            ->where('updated_at', '<', now()->subMinutes(10))->update(['status' => 'uncertain', 'updated_at' => now()]);
        $mailer = OutboundMail::mailer();
        if (! $mailer) {
            return self::SUCCESS;
        }
        for ($index = 0; $index < 20; $index++) {
            $recipient = DB::transaction(function () {
                $query = DB::table('account_announcement_recipients');
                $row = (clone $query)->where('status', 'queued')->orderBy('id')->lockForUpdate()->first();
                if ($row) {
                    $query->where('id', $row->id)->update(['status' => 'sending', 'updated_at' => now()]);
                }

                return $row;
            }, 3);
            if (! $recipient) {
                break;
            }

            $status = 'uncertain';
            try {
                $announcement = DB::table('account_announcements')->find($recipient->account_announcement_id);
                $html = $announcement->format === 'plain' ? null
                    : AccountAnnouncements::formattedMessage($announcement->message, $announcement->format);
                $text = $announcement->format === 'visual' ? AccountAnnouncements::plainMessage($html) : $announcement->message;
                $sent = $mailer->raw($text, function (Message $mail) use ($announcement, $recipient, $html): void {
                    $mail->to($recipient->email)->subject($announcement->subject);
                    if ($html !== null) {
                        $mail->getSymfonyMessage()->html($html);
                    }
                    foreach (DB::table('account_announcement_attachments')->where('account_announcement_id', $announcement->id)->orderBy('id')->get() as $file) {
                        $content = base64_decode($file->content, true);
                        if ($content === false) {
                            throw new \RuntimeException('Announcement attachment is unreadable.');
                        }
                        $mail->attachData($content, $file->name, ['mime' => $file->mime]);
                    }
                });
                if ($sent !== null) {
                    $status = 'sent';
                }
            } catch (Throwable) {
                // A transport error can occur after acceptance. Avoid a duplicate send.
                $this->warn('Delivery could not be confirmed for queue item '.$recipient->id.'.');
            }
            DB::table('account_announcement_recipients')->where('id', $recipient->id)->where('status', 'sending')
                ->update(['status' => $status, 'updated_at' => now()]);
        }

        return self::SUCCESS;
    }
}
