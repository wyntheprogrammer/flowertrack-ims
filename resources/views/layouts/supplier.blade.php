<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">

    <title>@yield('title', 'Dashboard') - FlowerTrack IMS</title>

    @vite(['resources/css/app.css', 'resources/js/app.js'])
    @include('shared.media-tools')
</head>

<body>
    @if (session('status'))
        <div role="status" data-notification="success">{{ session('status') }}</div>
    @endif

    <div class="supplier-layout">

        <!-- Sidebar -->
        <aside class="supplier-sidebar" id="supplierSidebar">

            <div class="sidebar-brand">
                <div class="sidebar-logo">
                    <img src="{{ asset('images/gemmas-logo.png') }}" alt="Gemma's Flower Shop Logo">
                </div>
            </div>

            <div class="sidebar-divider"></div>

            @php
                $supplierNavigation = [
                    ['dashboard', 'Dashboard', 'bi-house-door'],
                    ['flowers', 'Flower Management', 'bi-flower1'],
                    ['inventory', 'Inventory Management', 'bi-box-seam'],
                    ['batches', 'Batch Management', 'bi-layers'],
                    ['spoilage-prediction', 'Spoilage Prediction', 'bi-graph-up-arrow'],
                    ['clients', 'Client Management', 'bi-people'],
                    ['orders', 'Order Management', 'bi-cart3'],
                    ['deliveries', 'Delivery Management', 'bi-truck'],
                    ['sales-payments', 'Sales & Payments', 'bi-cash-coin'],
                    ['reports', 'Reports', 'bi-bar-chart'],
                    ['users', 'User Management', 'bi-person-gear'],
                    ['audit-trail', 'Audit Trail', 'bi-clock-history'],
                ];
            @endphp

            @php
                $account = auth()->user();
                $isAdmin = $account->role === \App\Models\User::ROLE_ADMIN;
                $isRider = $account->isDeliveryPersonnel();
                $roleLabel = $isRider ? 'Rider' : ($isAdmin ? 'Administrator' : 'Supplier');
                $dashboardSummary = $dashboard['summary'] ?? null;
                $alertCount = $dashboardSummary
                    ? $dashboardSummary['lowStockItems'] + $dashboardSummary['pendingOrders'] + ($dashboardSummary['spoilageRiskBatches'] ?? 0)
                    : null;
            @endphp

            <nav class="sidebar-nav">
                @if ($isRider)
                    <a href="{{ route('delivery.deliveries') }}" class="sidebar-link active" aria-current="page" aria-label="Assigned Deliveries" title="Assigned Deliveries">
                        <span class="sidebar-icon"><i class="bi bi-truck" aria-hidden="true"></i></span>
                        <span class="sidebar-label">Assigned Deliveries</span>
                    </a>
                    <a href="{{ route('password.change') }}" class="sidebar-link" aria-label="Change Password" title="Change Password">
                        <span class="sidebar-icon"><i class="bi bi-key" aria-hidden="true"></i></span>
                        <span class="sidebar-label">Change Password</span>
                    </a>
                @else
                @foreach ($supplierNavigation as [$module, $label, $icon])
                    @continue(! $isAdmin && in_array($module, ['reports', 'users', 'audit-trail'], true))
                    @php
                        $routeName = 'supplier.' . $module;
                        $isActive = request()->routeIs($routeName, $routeName . '.*');
                    @endphp

                    <a href="{{ route($routeName) }}" class="sidebar-link {{ $isActive ? 'active' : '' }}" @if ($isActive)
                    aria-current="page" @endif aria-label="{{ $label }}" title="{{ $label }}">
                        <span class="sidebar-icon">
                            <i class="bi {{ $icon }}" aria-hidden="true"></i>
                        </span>

                        <span class="sidebar-label">{{ $label }}</span>
                    </a>
                @endforeach
                @endif
            </nav>


            <div class="sidebar-divider"></div>

            <div class="sidebar-user">
                <div class="sidebar-avatar">
                    @if ($avatar = $account->presentationAvatar())
                        <img class="account-portrait rounded-circle" width="38" height="38" src="{{ $avatar }}" alt="{{ $account->name }}">
                    @else
                        {{ mb_strtoupper(mb_substr($account->name, 0, 1)) }}
                    @endif
                </div>
                <div class="sidebar-user-info">
                    <strong>{{ $account->name }}</strong>
                    <small>{{ $roleLabel }}</small>
                </div>
            </div>

            <form method="POST" action="{{ route('logout') }}" class="mt-3">
                @csrf

                <button type="submit" class="btn btn-outline-light w-100">
                    <i class="bi bi-box-arrow-right" aria-hidden="true"></i>
                    Sign Out
                </button>
            </form>

        </aside>

        <!-- Main Area -->
        <main class="supplier-main">

            <!-- Top Navbar -->
            <header class="supplier-navbar">

                <div class="navbar-left">


                    <button class="navbar-menu" type="button" id="supplierMenuToggle" aria-controls="supplierSidebar"
                        aria-expanded="true" aria-label="Toggle navigation">
                        <i class="bi bi-list" aria-hidden="true"></i>
                    </button>

                    <div class="navbar-brand">
                        <div class="navbar-brand-name">FlowerTrack IMS</div>
                        <div class="navbar-brand-subtitle">Inventory Management System</div>
                    </div>

                </div>

                <div class="navbar-right">

                    <div class="supplier-notifications">
                        <button class="navbar-icon" type="button" id="supplierNotificationToggle"
                            aria-controls="supplierNotificationPanel" aria-expanded="false"
                            aria-label="{{ $isRider ? 'Show delivery alerts' : 'Show inventory, order and spoilage alerts' }}">
                            <i class="bi bi-bell" aria-hidden="true"></i>
                            @if ($isRider)
                                <span class="notification-count" id="deliveryNotificationCount" hidden></span>
                            @elseif ($alertCount !== null && $alertCount > 0)
                                <span class="notification-count">{{ $alertCount > 99 ? '99+' : $alertCount }}</span>
                            @endif
                        </button>
                        <section id="supplierNotificationPanel" class="supplier-notification-panel"
                            aria-labelledby="supplierNotificationHeading" hidden>
                            <h2 id="supplierNotificationHeading">{{ $isRider ? 'Delivery Alerts' : 'Operational Alerts' }}</h2>
                            @if ($isRider)
                                <a href="{{ route('delivery.deliveries') }}">Assigned deliveries <span id="deliveryActiveCount">0</span></a>
                                <a href="{{ route('delivery.deliveries') }}">Delivered orders awaiting payment <span id="deliveryUnpaidCount">0</span></a>
                            @else
                            <a href="{{ route('supplier.inventory') }}">
                                Review low-stock items
                                @if ($dashboardSummary) · {{ number_format($dashboardSummary['lowStockItems']) }} @endif
                            </a>
                            <a href="{{ route('supplier.orders') }}">
                                Review pending orders
                                @if ($dashboardSummary) · {{ number_format($dashboardSummary['pendingOrders']) }} @endif
                            </a>
                            @if ($dashboardSummary)
                                <a href="{{ route('supplier.spoilage-prediction') }}">
                                    Review High / Critical spoilage risk · {{ number_format($dashboardSummary['spoilageRiskBatches'] ?? 0) }}
                                </a>
                                <p>Counts reflect the Dashboard snapshot. Refresh the Dashboard for current counts.</p>
                            @else
                                <p><a href="{{ route('supplier.dashboard') }}">Open Dashboard for current counts.</a></p>
                            @endif
                            @endif
                        </section>
                    </div>

                    <div class="navbar-date">
                        <i class="bi bi-calendar3" aria-hidden="true"></i> &nbsp; {{ now('Asia/Manila')->format('M d, Y') }}
                    </div>

                </div>

            </header>

            <!-- Page Content -->
            <section class="dashboard-content">
                @yield('content')
            </section>

        </main>

    </div>

    @include('components.loading')
</body>

</html>
