{{--
    Settings header main navigation, shared by partials/isolated-header and the Settings pages that
    carry their own header. Entries follow App\Main\TopMenu, as the global header does, so a user only
    sees the sections their privileges allow (was hard-coded for everyone until 15 Dec 2026).
--}}
@php
    $ssMenu = \App\Main\TopMenu::menu();
    $ssStudentMenu = $ssMenu['students']['sub_menu'] ?? [];
@endphp
<nav class="ss-mainnav" aria-label="Primary">
    <a href="{{ route('dashboard') }}" class="ss-mainnav__link">
        <i data-lucide="layout-dashboard"></i>
        <span>Dashboard</span>
    </a>
    @if(isset($ssMenu['course.management']))
        <a href="{{ route('courses') }}" class="ss-mainnav__link">
            <i data-lucide="book-open"></i>
            <span>Courses</span>
        </a>
    @endif
    @if($ssStudentMenu)
        <div class="ss-dropdown" data-ss-dropdown>
            <button type="button" class="ss-mainnav__link ss-mainnav__button" data-ss-dropdown-toggle aria-expanded="false">
                <i data-lucide="users"></i>
                <span>Students</span>
                <i data-lucide="chevron-down" class="ss-chevron"></i>
            </button>
            <div class="ss-dropdown__menu ss-dropdown__menu--students" data-ss-dropdown-menu>
                @if(isset($ssStudentMenu['admission']))
                    <a href="{{ route('admission') }}" class="ss-dropdown__item">
                        <span><i data-lucide="user-plus"></i></span>
                        Admission
                    </a>
                @endif
                @if(isset($ssStudentMenu['student']))
                    <a href="{{ route('student') }}" class="ss-dropdown__item">
                        <span><i data-lucide="graduation-cap"></i></span>
                        Student Records
                    </a>
                @endif
                @if(isset($ssStudentMenu['agent_management']))
                    <a href="{{ route('agent.management') }}" class="ss-dropdown__item">
                        <span><i data-lucide="briefcase-business"></i></span>
                        Agent Management
                    </a>
                @endif
            </div>
        </div>
    @endif
    @if(isset($ssMenu['site.setting']))
        <a href="{{ route('site.setting') }}" class="ss-mainnav__link ss-mainnav__link--active">
            <i data-lucide="settings"></i>
            <span>Settings</span>
        </a>
    @endif
</nav>
