{{--
    Group leader row — photo, name, desk extension and college email.

    One row per leader (normally one); nothing at all when the student's group
    has none assigned. $groupLeaders comes from App\Support\StudentGroupLeader.
--}}
@foreach(($groupLeaders ?? []) as $groupLeader)
    <div class="spf-leader">
        <img src="{{ $groupLeader['photo'] }}" alt="{{ $groupLeader['name'] }}" class="spf-leader__photo">

        <div class="spf-leader__who">
            <div class="spf-leader__role">Group leader</div>
            <div class="spf-leader__name">{{ $groupLeader['name'] }}</div>
        </div>

        <div class="spf-leader__meta">
            <div class="spf-leader__item">
                <div class="spf-leader__label">Phone extension</div>
                <div class="spf-leader__value">{{ $groupLeader['extension'] !== '' ? $groupLeader['extension'] : 'Not listed' }}</div>
            </div>
            <div class="spf-leader__item spf-leader__item--email">
                <div class="spf-leader__label">Email</div>
                <div class="spf-leader__value">
                    @if($groupLeader['email'] !== '')
                        <a href="mailto:{{ $groupLeader['email'] }}" class="spf-leader__link">{{ $groupLeader['email'] }}</a>
                    @else
                        Not listed
                    @endif
                </div>
            </div>
        </div>

        @if($groupLeader['email'] !== '')
            <a href="mailto:{{ $groupLeader['email'] }}" class="spf-leader__btn" aria-label="Email {{ $groupLeader['name'] }}" title="Email {{ $groupLeader['name'] }}">
                <i data-lucide="mail" class="w-4 h-4"></i>
            </a>
        @endif
    </div>
@endforeach
