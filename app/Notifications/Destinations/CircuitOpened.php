<?php

namespace App\Notifications\Destinations;

use App\Models\Destination;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class CircuitOpened extends Notification implements ShouldQueue
{
    use Queueable;

    /**
     * Create a new notification instance.
     */
    public function __construct(public Destination $destination) {}

    /**
     * Get the notification's delivery channels.
     *
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    /**
     * Get the mail representation of the notification.
     */
    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject(__('Deliveries to :name are paused', ['name' => $this->destination->name]))
            ->line(__('Deliveries to :name failed :count times in a row, so the gateway has stopped sending to it.', [
                'name' => $this->destination->name,
                'count' => config('gateway.circuit_breaker_threshold'),
            ]))
            ->line(__('New events wait for it. Every 5 minutes the gateway sends one of them to check whether it has recovered, and emails you when it has.'))
            ->action(__('View destination'), route('destinations.show', [
                'current_team' => $this->destination->team->slug,
                'destination' => $this->destination,
            ]));
    }
}
