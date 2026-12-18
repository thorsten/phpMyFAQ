<?php

declare(strict_types=1);

namespace phpMyFAQ\Security\Fixtures;

use phpMyFAQ\Security\Attribute\ChecksObject;
use phpMyFAQ\Security\Attribute\MayCheckObject;
use phpMyFAQ\Security\ObjectAccess\FaqAction;
use phpMyFAQ\Security\ObjectAccess\ObjectAccessLog;
use phpMyFAQ\Security\ObjectAccess\RecordsObjectAccess;

final class ObjectCheckFixtureController implements RecordsObjectAccess
{
    public ?ObjectAccessLog $log = null;

    #[\Override]
    public function recordObjectAccessIn(ObjectAccessLog $log): void
    {
        $this->log = $log;
    }

    #[ChecksObject(FaqAction::Edit)]
    #[MayCheckObject(FaqAction::Publish)]
    public function update(): void
    {
    }

    #[MayCheckObject(FaqAction::Publish)]
    public function listing(): void
    {
    }

    public function undeclared(): void
    {
    }
}
