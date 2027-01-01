<?php

namespace Tests\Unit;

use App\Support\SmsText;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class SmsTextTest extends TestCase
{
    #[DataProvider('texts')]
    public function test_it_counts_characters_and_parts(string $text, int $length, int $parts): void
    {
        $this->assertSame(['length' => $length, 'parts' => $parts], SmsText::measure($text));
    }

    public static function texts(): array
    {
        return [
            'one full english part' => [str_repeat('a', 160), 160, 1],
            'just over' => [str_repeat('a', 161), 161, 2],
            'two full parts' => [str_repeat('a', 306), 306, 2],
            'three' => [str_repeat('a', 307), 307, 3],
            'bracket counts twice' => [str_repeat('a', 159).'[', 161, 2],
            'backslash counts twice' => ['\\', 2, 1],
            'dollar is a normal character' => [str_repeat('$', 160), 160, 1],
            'one full arabic part' => [str_repeat('م', 70), 70, 1],
            'two arabic parts' => [str_repeat('م', 71), 71, 2],
            'one odd character shrinks the parts' => [str_repeat('a', 70).'×', 71, 2],
            'emoji takes two' => ['😀', 2, 1],
        ];
    }
}
