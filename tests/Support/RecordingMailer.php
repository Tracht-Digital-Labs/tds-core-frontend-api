<?php
declare(strict_types=1);

namespace Tds\CoreFrontendApi\Tests\Support;

use Tds\Frontend\Contract\Email;
use Tds\Frontend\Contract\Mailer;

final class RecordingMailer implements Mailer
{
    /** @var list<Email> */
    public array $sent = [];

    public function send(Email $email): void
    {
        $this->sent[] = $email;
    }

    public function isConfigured(): bool
    {
        return true;
    }
}
