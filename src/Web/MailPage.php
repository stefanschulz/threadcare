<?php

declare(strict_types=1);

namespace ThreadCare\Web;

use ThreadCare\Activity\ActivityLog;
use Closure;
use InvalidArgumentException;
use ThreadCare\Mail\Mailer;
use ThreadCare\Mail\MailFailed;
use ThreadCare\Mail\MailSettings;
use ThreadCare\Mail\Notifier;
use ThreadCare\Site\SiteStore;

/** The settings of the mails. For a logged-in administrator only (see {@see App}). */
final class MailPage
{
    /** @param Closure(MailSettings, int): Mailer $mailer */
    public function __construct(
        private readonly string $data,
        private readonly Closure $mailer,
        private readonly Request $request,
        private readonly string $csrf,
    ) {
    }

    public function handle(): Response
    {
        $old = MailSettings::load($this->data);
        if (!$this->request->isPost()) {
            return $this->page($old, '', '', 200);
        }
        $post = fn (string $name): string => trim((string) $this->request->post($name));
        $password = (string) $this->request->post('password');
        // an empty field keeps the password, but never takes it along to another server or account
        if ($password === '' && $old !== null && $old->host === $post('host') && $old->user === $post('user')) {
            $password = $old->password;
        }
        try {
            $settings = new MailSettings(
                $post('to'),
                $post('from'),
                $post('transport'),
                $post('host'),
                (int) $post('port'),
                $post('security'),
                $post('user'),
                $post('user') === '' ? '' : $password,
                $post('summary'),
            );
        } catch (InvalidArgumentException $e) {
            return $this->page($old, $e->getMessage(), '', 400);
        }
        $settings->save($this->data);
        $activity = new ActivityLog($this->data . '/activity.log');
        $activity->record('mail.settings', 'admin', $this->request->remoteAddress);
        if ($this->request->post('test') === null) {
            return $this->page($settings, '', 'Saved.', 200);
        }
        $limit = $this->request->maxExecutionTime > 0 ? $this->request->maxExecutionTime : 30;
        try {
            ($this->mailer)($settings, max(2, min($limit, 30) - 1))->send('ThreadCare: test mail', "Mail from ThreadCare works.\n");
        } catch (MailFailed $e) {
            $activity->record('mail.failed', 'admin', $this->request->remoteAddress, ['reason' => $e->getMessage(), 'test' => true]);

            return $this->page($settings, 'Saved, but the test mail was not sent. ' . $e->getMessage(), '', 200);
        }

        $activity->record('mail.test', 'admin', $this->request->remoteAddress);

        return $this->page($settings, '', 'Saved, and the test mail was handed over.', 200);
    }

    private function page(?MailSettings $s, string $error, string $ok, int $status): Response
    {
        $last = (new Notifier($this->data, new SiteStore($this->data), $this->mailer))->lastError();
        $input = static fn (string $name, string $label, string $value, string $type = 'text'): string => '<label>' . $label
            . '<input type="' . $type . '" name="' . $name . '" value="' . Html::e($value) . '"></label>';
        $select = static function (string $name, string $label, array $options, string $current): string {
            $html = "<label>$label<select name=\"$name\">";
            foreach ($options as $value => $text) {
                $html .= '<option value="' . $value . '"' . ($value === $current ? ' selected' : '') . ">$text</option>";
            }

            return "$html</select></label>";
        };

        return Html::page('System', Html::systemTabs('mail') . Html::notice($error) . Html::notice($ok, 'ok')
            . ($last === '' ? '' : Html::notice("The last mail was not sent. $last", 'warning'))
            . ($s === null ? '<p>No mail is sent until this is set up.</p>' : '')
            . '<p>A summary of all sites, and a mail when a site stops answering. Mails are sent by the cron address.</p>'
            . '<form method="post" action="?page=system&amp;part=mail" class="card">' . Html::token($this->csrf)
            . $input('to', 'Recipient', $s->to ?? '', 'email')
            . $input('from', 'Sender', $s->from ?? '', 'email')
            . $select('summary', 'Summary', ['daily' => 'Daily', 'weekly' => 'Weekly'], $s->summary ?? 'weekly')
            . $select('transport', 'Send with', ['mail' => 'mail() of the host', 'smtp' => 'SMTP'], $s->transport ?? 'mail')
            // shown only for SMTP (app.css); hidden, the values stay and are kept
            . '<div class="smtp">'
            . $input('host', 'SMTP host', $s->host ?? '')
            . $input('port', 'SMTP port', (string) ($s->port ?? 587), 'number')
            . $select('security', 'Encryption', ['starttls' => 'STARTTLS (port 587)', 'tls' => 'TLS (port 465)', 'none' => 'None, without a login'], $s->security ?? 'starttls')
            . $input('user', 'SMTP user', $s->user ?? '')
            . '<label>SMTP password' . (($s->password ?? '') === '' ? '' : ' (stored; leave empty to keep it)')
            . '<input type="password" name="password" autocomplete="new-password"></label></div>'
            . '<button name="save" value="1">Save</button> <button name="test" value="1">Save and send a test mail</button></form>', $this->csrf, $status, true, 'system');
    }
}
