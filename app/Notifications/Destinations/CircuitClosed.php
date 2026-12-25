<?php

namespace App\Notifications\Destinations;

use App\Models\Destination;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class CircuitClosed extends Notification implements ShouldQueue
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
            ->subject(__('Deliveries to :name have resumed', ['name' => $this->destination->name]))
            ->line(__(':name is responding again, so the gateway has resumed sending to it.', ['name' => $this->destination->name]))
            ->line(__('The events that waited are being sent now, a few per second.'))
            ->action(__('View destination'), route('destinations.show', [
                'current_team' => $this->destination->team->slug,
                'destination' => $this->destination,
            ]));
    }
}
