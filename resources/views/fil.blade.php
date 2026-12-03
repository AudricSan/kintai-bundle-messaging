@component('layouts.app', ['titre' => $conversation->subject])
    <h1>{{ $conversation->subject }}</h1>
    <p>
        <small>
            {{ $conversation->magasin }}
            · {{ __('messaging.participants') }} : {{ collect($participants)->pluck('nom')->implode(', ') }}
        </small>
    </p>

    @if (session('statut'))
        <p role="status">{{ session('statut') }}</p>
    @endif

    @if ($errors->any())
        <ul role="alert">
            @foreach ($errors->all() as $erreur)
                <li>{{ $erreur }}</li>
            @endforeach
        </ul>
    @endif

    @foreach ($messages as $message)
        <article class="card" id="message-{{ $message->id }}">
            <header>
                <strong>{{ $message->auteur ?? '?' }}</strong>
                <small>{{ \Illuminate\Support\Carbon::parse($message->sent_at, 'UTC')->timezone(date_default_timezone_get())->format('Y-m-d H:i') }}</small>
            </header>
            <p>{!! nl2br(e($message->body)) !!}</p>

            @if ((int) $message->sender_id === $utilisateur)
                <form method="post" action="{{ route('bundle.messaging.destroy-message', [$conversation->id, $message->id]) }}">
                    @csrf
                    <button class="button" type="submit" data-confirm="{{ __('messaging.delete_message_confirm') }}">{{ __('messaging.delete_message') }}</button>
                </form>
            @endif
        </article>
    @endforeach

    <form method="post" action="{{ route('bundle.messaging.reply', $conversation->id) }}">
        @csrf
        <label for="messaging-reponse">{{ __('messaging.field_body') }}</label>
        <textarea id="messaging-reponse" name="body" rows="4" maxlength="{{ \Kintai\Bundles\Messaging\Messagerie::MESSAGE_MAX }}" required></textarea>
        <button class="button" type="submit">{{ __('messaging.reply') }}</button>
    </form>

    <form method="post" action="{{ route('bundle.messaging.hide', $conversation->id) }}">
        @csrf
        <button class="button" type="submit" data-confirm="{{ __('messaging.hide_confirm') }}">{{ __('messaging.hide') }}</button>
    </form>

    <p><a href="{{ route('bundle.messaging.index') }}">{{ __('messaging.back') }}</a></p>
@endcomponent
