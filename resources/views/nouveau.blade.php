@component('layouts.app', ['titre' => __('messaging.compose_title')])
    <h1>{{ __('messaging.compose_title') }}</h1>

    @if ($errors->any())
        <ul role="alert">
            @foreach ($errors->all() as $erreur)
                <li>{{ $erreur }}</li>
            @endforeach
        </ul>
    @endif

    @if ($cibles === [])
        <p>{{ __('messaging.no_target') }}</p>
    @else
        <form method="post" action="{{ route('bundle.messaging.store') }}">
            @csrf
            <label for="messaging-magasin">{{ __('messaging.field_store') }}</label>
            <select id="messaging-magasin" name="store_id" required>
                @foreach ($cibles as $id => $magasin)
                    <option value="{{ $id }}" @selected((string) old('store_id') === (string) $id)>{{ $magasin['nom'] }}</option>
                @endforeach
            </select>

            {{-- Sans script : tous les membres des magasins sont listés par groupe ; le serveur refuse un destinataire hors du magasin choisi. --}}
            <label for="messaging-destinataires">{{ __('messaging.field_recipients') }}</label>
            <select id="messaging-destinataires" name="recipients[]" multiple size="8" required>
                @foreach ($cibles as $id => $magasin)
                    <optgroup label="{{ $magasin['nom'] }}">
                        @forelse ($magasin['membres'] as $membreId => $nom)
                            <option value="{{ $membreId }}" @selected(in_array((string) $membreId, array_map('strval', (array) old('recipients')), true))>{{ $nom }}</option>
                        @empty
                            <option value="" disabled>{{ __('messaging.no_member') }}</option>
                        @endforelse
                    </optgroup>
                @endforeach
            </select>
            <small>{{ __('messaging.field_recipients_hint') }}</small>

            <label for="messaging-objet">{{ __('messaging.field_subject') }}</label>
            <input id="messaging-objet" type="text" name="subject" maxlength="{{ \Kintai\Bundles\Messaging\Messagerie::OBJET_MAX }}" value="{{ old('subject') }}" required>

            <label for="messaging-corps">{{ __('messaging.field_body') }}</label>
            <textarea id="messaging-corps" name="body" rows="6" maxlength="{{ \Kintai\Bundles\Messaging\Messagerie::MESSAGE_MAX }}" required>{{ old('body') }}</textarea>

            <button class="button" type="submit">{{ __('messaging.send') }}</button>
        </form>
    @endif

    <p><a href="{{ route('bundle.messaging.index') }}">{{ __('messaging.back') }}</a></p>
@endcomponent
