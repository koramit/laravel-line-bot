<?php

namespace Koramit\LaravelLINEBot\Tests;

use Koramit\LaravelLINEBot\DTOs\Emoji;
use Koramit\LaravelLINEBot\DTOs\Mention;
use Koramit\LaravelLINEBot\DTOs\PostbackAction;
use Koramit\LaravelLINEBot\Exceptions\InvalidSubstitutionKeyException;
use Koramit\LaravelLINEBot\LINEMessageObject;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class LINEMessageObjectTest extends TestCase
{
    public function test_text_message_maps_emoji_positions_and_quote_token(): void
    {
        $message = (new LINEMessageObject)->text(
            'Hi $ there $',
            [new Emoji('product', 'first'), new Emoji('product', 'second')],
            'quote-token',
        );

        $this->assertSame([[
            'type' => 'text',
            'text' => 'Hi $ there $',
            'quoteToken' => 'quote-token',
            'emojis' => [
                ['index' => 3, 'productId' => 'product', 'emojiId' => 'first'],
                ['index' => 11, 'productId' => 'product', 'emojiId' => 'second'],
            ],
        ]], $message->get());
    }

    public function test_sticker_message_and_quick_reply_actions_are_combined(): void
    {
        $message = (new LINEMessageObject)
            ->sticker('package', 'sticker', 'quote-token')
            ->quickReply([new PostbackAction('Choose', 'choice=one')]);

        $this->assertSame([[
            'type' => 'sticker',
            'packageId' => 'package',
            'stickerId' => 'sticker',
            'quoteToken' => 'quote-token',
            'quickReply' => [
                'items' => [[
                    'type' => 'action',
                    'action' => [
                        'type' => 'postback',
                        'label' => 'Choose',
                        'data' => 'choice=one',
                    ],
                ]],
            ],
        ]], $message->get());
    }

    #[DataProvider('emojiPositions')]
    public function test_text_v2_accepts_placeholders_at_the_start_and_later_positions(string $text): void
    {
        $message = (new LINEMessageObject)->textV2($text, [new Emoji('product', 'emoji')]);

        $this->assertSame([[
            'type' => 'textV2',
            'text' => $text,
            'substitution' => [
                'emoji' => ['type' => 'emoji', 'productId' => 'product', 'emojiId' => 'emoji'],
            ],
        ]], $message->get());
    }

    public static function emojiPositions(): array
    {
        return [
            'start' => ['{emoji} hello'],
            'middle' => ['hello {emoji} world'],
            'end' => ['hello {emoji}'],
            'only placeholder' => ['{emoji}'],
            'after Unicode' => ['สวัสดี {emoji}'],
        ];
    }

    public function test_text_v2_accepts_adjacent_placeholders_starting_at_zero(): void
    {
        $message = (new LINEMessageObject)->textV2(
            '{person}{emoji}',
            [new Mention('user', 'Urecipient'), new Emoji('product', 'emoji')],
            'quote-token',
        );

        $this->assertSame([[
            'type' => 'textV2',
            'text' => '{person}{emoji}',
            'substitution' => [
                'person' => ['type' => 'mention', 'mentionee' => ['type' => 'user', 'userId' => 'Urecipient']],
                'emoji' => ['type' => 'emoji', 'productId' => 'product', 'emojiId' => 'emoji'],
            ],
            'quoteToken' => 'quote-token',
        ]], $message->get());
    }

    #[DataProvider('invalidPlaceholders')]
    public function test_text_v2_still_rejects_invalid_placeholders(string $text): void
    {
        $message = new LINEMessageObject;
        $this->expectException(InvalidSubstitutionKeyException::class);

        $message->textV2($text, [new Emoji('product', 'emoji')]);
    }

    public static function invalidPlaceholders(): array
    {
        return [
            'missing closing brace' => ['{emoji'],
            'missing opening brace' => ['emoji}'],
            'closing brace before opening brace' => ['}emoji{'],
            'more placeholders than substitutions' => ['{first} {second}'],
        ];
    }
}
