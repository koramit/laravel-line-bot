<?php

namespace Koramit\LaravelLINEBot\Tests;

use Illuminate\Http\Client\Request;
use Illuminate\Notifications\Events\NotificationSent;
use Illuminate\Notifications\Notifiable;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification as NotificationFacade;
use Koramit\LaravelLINEBot\Channels\LINEChannel;
use Koramit\LaravelLINEBot\DTOs\LINEMessagingAPIResponseDto;
use Koramit\LaravelLINEBot\Exceptions\LINENotificationFailedException;
use Koramit\LaravelLINEBot\LINEMessageObject;

class LINEChannelTest extends TestCase
{
    public function test_a_notifiable_route_supplies_the_recipient(): void
    {
        Http::fake(['*' => Http::response([], 200)]);
        $notifiable = new class
        {
            use Notifiable;

            public function routeNotificationForLine(LineChannelTestNotification $notification): string
            {
                return 'Urecipient';
            }
        };

        $notifiable->notify(new LineChannelTestNotification);

        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request) => $request->url() === config('line.bot_push_endpoint')
            && $request->method() === 'POST'
            && $request['to'] === 'Urecipient'
            && $request['messages'] === [['type' => 'text', 'text' => 'Your order has shipped.']]);
    }

    public function test_an_already_accepted_push_for_an_on_demand_route_is_reported_as_sent(): void
    {
        Http::fake(['*' => Http::response([], 409, ['X-Line-Accepted-Request-Id' => 'original-request'])]);
        Event::fake([NotificationSent::class]);

        NotificationFacade::route('line', 'Cgroup')->notify(new LineChannelTestNotification);

        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request) => $request['to'] === 'Cgroup');
        Event::assertDispatched(NotificationSent::class, fn (NotificationSent $event) => $event->channel === LINEChannel::class
            && $event->response instanceof LINEMessagingAPIResponseDto
            && $event->response->lineAcceptedRequestId === 'original-request');
    }

    public function test_a_missing_route_does_not_send_a_push(): void
    {
        Http::fake();

        NotificationFacade::route('line', null)->notify(new LineChannelTestNotification);

        Http::assertNothingSent();
    }

    public function test_a_rejected_push_throws_and_preserves_the_response(): void
    {
        Http::fake(['*' => Http::response(['message' => 'Bad recipient'], 400, ['X-Line-Request-Id' => 'rejected-request'])]);
        Event::fake([NotificationSent::class]);

        try {
            NotificationFacade::route('line', 'Urecipient')->notify(new LineChannelTestNotification);
            $this->fail('Expected the notification push to fail.');
        } catch (LINENotificationFailedException $exception) {
            $this->assertSame(400, $exception->response->status);
            $this->assertSame('rejected-request', $exception->response->lineRequestId);
            $this->assertSame(['message' => 'Bad recipient'], $exception->response->data);
        }

        Event::assertNotDispatched(NotificationSent::class);
    }
}

class LineChannelTestNotification extends Notification
{
    public function via(object $notifiable): array
    {
        return [LINEChannel::class];
    }

    public function toLine(object $notifiable): LINEMessageObject
    {
        return (new LINEMessageObject)->text('Your order has shipped.');
    }
}
