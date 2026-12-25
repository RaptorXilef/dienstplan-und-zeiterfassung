<?php

declare(strict_types=1);

namespace App\Contracts\Notifications;

use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\UserId;

final readonly class NotificationDispatchItem
{
    public string $title;
    public string $body;
    public ?string $actionUrl;
    public ?string $emailHtmlBody;
    public ?string $emailTextBody;
    public ?string $referenceType;
    public ?string $referenceId;

    public function __construct(
        public UserId $recipientUserId,
        public ?FacilityId $facilityId,
        public NotificationType $type,
        string $title,
        string $body,
        ?string $actionUrl = null,
        ?string $emailHtmlBody = null,
        ?string $emailTextBody = null,
        ?string $referenceType = null,
        ?string $referenceId = null,
        public bool $isSystemLevelMail = false,
    ) {
        $trimmedTitle = trim($title);
        if ($trimmedTitle === '') {
            throw new \InvalidArgumentException('Notification title must not be empty.');
        }

        $trimmedBody = trim($body);
        if ($trimmedBody === '') {
            throw new \InvalidArgumentException('Notification body must not be empty.');
        }

        $trimmedUrl = $actionUrl !== null ? trim($actionUrl) : null;
        $trimmedHtml = $emailHtmlBody !== null ? trim($emailHtmlBody) : null;
        $trimmedText = $emailTextBody !== null ? trim($emailTextBody) : null;
        $trimmedRefType = $referenceType !== null ? trim($referenceType) : null;
        $trimmedRefId = $referenceId !== null ? trim($referenceId) : null;

        $this->title = $trimmedTitle;
        $this->body = $trimmedBody;
        $this->actionUrl = $trimmedUrl === '' ? null : $trimmedUrl;
        $this->emailHtmlBody = $trimmedHtml === '' ? null : $trimmedHtml;
        $this->emailTextBody = $trimmedText === '' ? null : $trimmedText;
        $this->referenceType = $trimmedRefType === '' ? null : $trimmedRefType;
        $this->referenceId = $trimmedRefId === '' ? null : $trimmedRefId;
    }
}
