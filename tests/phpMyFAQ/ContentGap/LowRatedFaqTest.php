<?php

declare(strict_types=1);

namespace phpMyFAQ\ContentGap;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(LowRatedFaq::class)]
final class LowRatedFaqTest extends TestCase
{
    public function testItSerialisesEveryField(): void
    {
        $faq = new LowRatedFaq(12, 'de', 'Wie geht das?', 1.5, 4, ['outdated' => 2, 'unclear' => 1]);

        $this->assertSame(
            [
                'faqId' => 12,
                'language' => 'de',
                'question' => 'Wie geht das?',
                'averageRating' => 1.5,
                'votes' => 4,
                'reasons' => ['outdated' => 2, 'unclear' => 1],
            ],
            $faq->jsonSerialize(),
        );
        $this->assertSame(
            '{"faqId":12,"language":"de","question":"Wie geht das?","averageRating":1.5,"votes":4,"reasons":{"outdated":2,"unclear":1}}',
            json_encode($faq),
        );
    }
}
