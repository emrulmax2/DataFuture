{{--
    Group tutor row — photo, name, desk extension and college email.

    Skipped when the student has no tutor on their latest term's plans.
    $groupTutor comes from App\Support\StudentGroupTutor.
--}}
@if(!empty($groupTutor))
    <div class="spf-tutor">
        <img src="{{ $groupTutor['photo'] }}" alt="{{ $groupTutor['name'] }}" class="spf-tutor__photo">

        <div class="spf-tutor__who">
            <div class="spf-tutor__role">Group tutor</div>
            <div class="spf-tutor__name">{{ $groupTutor['name'] }}</div>
        </div>

        <div class="spf-tutor__meta">
            <div class="spf-tutor__item">
                <div class="spf-tutor__label">Phone extension</div>
                <div class="spf-tutor__value">{{ $groupTutor['extension'] !== '' ? $groupTutor['extension'] : 'Not listed' }}</div>
            </div>
            <div class="spf-tutor__item spf-tutor__item--email">
                <div class="spf-tutor__label">Email</div>
                <div class="spf-tutor__value">
                    @if($groupTutor['email'] !== '')
                        <a href="mailto:{{ $groupTutor['email'] }}" class="spf-tutor__link">{{ $groupTutor['email'] }}</a>
                    @else
                        Not listed
                    @endif
                </div>
            </div>
        </div>

        @if($groupTutor['email'] !== '')
            <a href="mailto:{{ $groupTutor['email'] }}" class="spf-tutor__btn" aria-label="Email {{ $groupTutor['name'] }}" title="Email {{ $groupTutor['name'] }}">
                <i data-lucide="mail" class="w-4 h-4"></i>
            </a>
        @endif
    </div>
@endif
