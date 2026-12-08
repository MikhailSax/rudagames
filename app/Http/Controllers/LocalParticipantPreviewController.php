<?php

namespace App\Http\Controllers;

use App\Models\Participant;
use App\Services\ParticipantAuth\Provider;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class LocalParticipantPreviewController
{
    public function __invoke(Request $request): RedirectResponse
    {
        abort_unless(app()->isLocal()
            && in_array($request->getHost(), ['localhost', '127.0.0.1'], true)
            && in_array($request->server('REMOTE_ADDR'), ['127.0.0.1', '::1'], true), 404);

        $captain = Participant::query()->firstOrCreate(
            ['provider' => Provider::VK->value, 'provider_subject' => 'local-preview-captain'],
            ['name' => 'Тестовый капитан'],
        );
        abort_if($captain->messenger_id !== null, 409);

        Auth::guard('participant')->login($captain);

        return redirect()->route('play.account')
            ->withHeaders(['Cache-Control' => 'no-store', 'Referrer-Policy' => 'no-referrer']);
    }
}
