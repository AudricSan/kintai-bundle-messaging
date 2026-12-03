@component('layouts.app', ['titre' => __('messaging.page_title')])
    <h1>{{ __('messaging.page_title') }}</h1>
    <p>{{ __('messaging.page_hint') }}</p>

    @if (session('statut'))
        <p role="status">{{ session('statut') }}</p>
    @endif

    <p>
        <a class="button" href="{{ route('bundle.messaging.create') }}">{{ __('messaging.new') }}</a>
    </p>

    <nav aria-label="{{ __('messaging.page_title') }}">
        @foreach (['recus' => 'messaging.tab_inbox', 'envoyes' => 'messaging.tab_sent', 'non_lus' => 'messaging.tab_unread'] as $cle => $libelle)
            <a href="{{ route('bundle.messaging.index', ['onglet' => $cle]) }}" @if ($onglet === $cle) aria-current="page" @endif>{{ __($libelle) }}</a>
        @endforeach
    </nav>

    @forelse ($conversations as $fil)
        <article class="card" id="fil-{{ $fil->id }}">
            <header>
                @if ($fil->non_lue)
                    <strong>{{ __('messaging.unread_badge') }}</strong>
                @endif
                <a href="{{ route('bundle.messaging.show', $fil->id) }}">{{ $fil->subject }}</a>
                <small>
                    {{ $fil->magasin }}
                    · {{ __('messaging.by', ['auteur' => $fil->createur ?? '?']) }}
                    · {{ \Illuminate\Support\Carbon::parse($fil->last_message_at, 'UTC')->timezone(date_default_timezone_get())->format('Y-m-d H:i') }}
                </small>
            </header>
            <p>{{ __('messaging.last_message_by', ['auteur' => $fil->dernier_auteur ?? '?', 'texte' => \Illuminate\Support\Str::limit($fil->dernier_message, 120)]) }}</p>
        </article>
    @empty
        <p>{{ __('messaging.none') }}</p>
    @endforelse
@endcomponent
