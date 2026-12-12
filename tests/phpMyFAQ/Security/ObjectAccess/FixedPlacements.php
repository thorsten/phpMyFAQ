<?php

declare(strict_types=1);

namespace phpMyFAQ\Security\ObjectAccess;

/**
 * A resolver that answers with the placements a test hands it.
 */
final readonly class FixedPlacements implements ObjectPlacementResolver
{
    /** @var list<Placement> */
    private array $placements;

    public function __construct(Placement ...$placements)
    {
        $this->placements = array_values($placements);
    }

    #[\Override]
    public function placementsOf(StoredFaq|StoredFaqInLanguage|StoredAttachment $subject): array
    {
        return $this->placements;
    }
}
