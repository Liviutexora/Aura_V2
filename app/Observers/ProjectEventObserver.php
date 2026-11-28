<?php

namespace App\Observers;

use App\Models\ProjectEvent;
use App\Services\NotificationService;

class ProjectEventObserver
{
    public function __construct(private NotificationService $notifications) {}

    public function created(ProjectEvent $event): void
    {
        if (! config('notifications.enabled')) {
            return;
        }
        $title = match ($event->event_type) {
            'project_accepted' => 'Proiect acceptat',
            'project_completed' => 'Proiect finalizat',
            'mission_assigned' => 'Misiune nouă',
            'reminder_sent' => 'Memento misiune',
            'submission_reviewed' => $event->to_status === 'approved' ? 'Verificare aprobată' : 'Verificare respinsă',
            default => null,
        };
        if ($title === null) {
            return;
        }
        $project = $event->project;
        $user = $project->user;
        $this->notifications->enqueue($user, 'project-event:'.$event->event_key, [
            'title' => $title,
            'body' => $event->mission_id ? 'Ai o actualizare pentru misiunea „'.$event->mission->title.'”.' : 'Ai o actualizare pentru proiectul „'.$project->title.'”.',
            'category' => $event->mission_id ? 'missions' : 'projects',
            'internal_link' => $event->mission_id ? '/missions/'.$event->mission_id : '/projects/'.$project->id,
            'metadata' => ['project_event_id' => $event->id],
        ], 'project_event', $event->id);
        if ($event->event_type === 'project_completed' && $project->participation_type === 'explorer'
            && $user->projects()->where('participation_type', 'explorer')->where('status', 'completed')->count() === 1) {
            $this->notifications->enqueue($user, 'mentor-unlocked', [
                'title' => 'Ai îndeplinit condiția de progres pentru Mentor',
                'body' => 'Ai finalizat primul proiect Explorator. Participarea ca Mentor depinde în continuare de abonament și de oportunitățile disponibile.',
                'category' => 'projects', 'internal_link' => '/opportunities',
            ], 'project_event', $event->id);
        }
    }
}
