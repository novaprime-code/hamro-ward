<?php

declare(strict_types=1);

namespace App\Modules\Corrections\Notifications;

use App\Modules\Accounts\Notifications\Localised;
use App\Modules\Accounts\Support\PublicUrl;
use App\Modules\Issues\Enums\ModerationState;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * "We looked at the mistake you reported" (HW-E15-F02-T02).
 *
 * It quotes nothing the sender wrote and nothing the moderator wrote. Anybody
 * can type anybody's address into the form, so a mail that repeated the
 * message would be a way to send a stranger any text through this site; and a
 * moderator's note is written for colleagues.
 */
final class CorrectionDecided extends Notification
{
    use Localised;

    public function __construct(
        public readonly string $publicId,
        public readonly ModerationState $outcome,
        public readonly string $pagePath,
        string $locale,
    ) {
        $this->locale = $locale;
    }

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $locale = $this->locale;

        return (new MailMessage)
            ->subject($this->say([
                'ne' => 'हाम्रो वडा — तपाईंले पठाउनुभएको सच्याउने अनुरोध {0}',
                'en' => 'Hamro Ward — the correction you sent, {0}',
            ], $locale, $this->publicId))
            ->greeting($this->say(['ne' => 'नमस्ते,', 'en' => 'Hello,'], $locale))
            ->line($this->say($this->outcomeLine(), $locale))
            ->action($this->say(['ne' => 'पृष्ठ हेर्नुहोस्', 'en' => 'See the page'], $locale), $this->pageUrl())
            ->line($this->say([
                'ne' => 'यो सन्देश एक पटक मात्र पठाइन्छ। फारममा तपाईंले छोड्नुभएको ठेगाना अब मेटाइन्छ। तपाईंले केही पठाउनुभएको थिएन भने यो सन्देश बेवास्ता गर्नुहोस्।',
                'en' => 'This is the only message we send about it, and an address left on the form is now erased. If you did not send a correction, ignore this message.',
            ], $locale));
    }

    /** @return array{ne: string, en: string} */
    private function outcomeLine(): array
    {
        return match ($this->outcome) {
            ModerationState::Approved => [
                'ne' => 'तपाईंले औंल्याउनुभएको गल्ती मध्यस्थकर्ताले हेरे र स्वीकार गरे। त्यो विवरण सच्याइनेछ। धन्यवाद।',
                'en' => 'A moderator looked at the mistake you pointed out and agreed with you. The record will be corrected. Thank you.',
            ],
            ModerationState::Rejected => [
                'ne' => 'तपाईंले औंल्याउनुभएको कुरा मध्यस्थकर्ताले हेरे, तर पृष्ठमा परिवर्तन गरेनन्। तपाईंसँग सूचना, राजपत्र वा आधिकारिक पृष्ठको लिंक छ भने त्यसैसहित फेरि पठाउन सक्नुहुन्छ।',
                'en' => 'A moderator looked at what you pointed out and did not change the page. If you have a link to a notice, a gazette or an official page, you can send it again with that.',
            ],
            default => [
                'ne' => 'तपाईंले पठाउनुभएको सच्याउने अनुरोध पृष्ठमा परिवर्तन नगरी बन्द गरिएको छ।',
                'en' => 'The correction you sent has been closed without a change to the page.',
            ],
        };
    }

    /** The path was checked to start with "/" when the correction arrived. */
    private function pageUrl(): string
    {
        return rtrim(PublicUrl::root() ?? (string) config('app.url'), '/').'/'.ltrim($this->pagePath, '/');
    }
}
