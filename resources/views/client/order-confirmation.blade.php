@extends('layouts.client')

@section('title', ($history ?? false) ? 'Order details' : 'Order confirmation')
@section('body-class', ($history ?? false) ? 'shop-checkout shop-orders' : 'shop-checkout')

@push('page-assets')
    @vite('resources/css/client/checkout.css')
@endpush

@section('content')
    @if (session('status'))
        <div role="status" data-notification="success">{{ session('status') }}</div>
    @endif
    <section class="shop-width checkout-page" aria-labelledby="order-title">
        <header class="checkout-heading" data-shop-back-top-threshold>
            <div>
                <h1 id="order-title" tabindex="-1">Order {{ $order->code }}</h1>
                <p class="checkout-confirmation-status">{{ $order->status === 'Pending' ? 'Pending confirmation' : $order->status }}</p>
            </div>
            <div>
                <a class="checkout-link" href="{{ route('client.orders') }}">{{ ($history ?? false) ? 'Back to My Orders' : 'My Orders' }}</a>
                @if ($history ?? false)
                    <a class="checkout-link ms-3" href="{{ route('client.tracking', $order) }}">Track order</a>
                @else
                    <a class="checkout-link ms-3" href="{{ route('client.cart') }}">Back to cart</a>
                @endif
            </div>
        </header>

        <div class="checkout-layout">
            <section aria-labelledby="ordered-flowers">
                <h2 id="ordered-flowers">Ordered flowers</h2>
                @foreach ($order->items as $item)
                    <article class="checkout-item checkout-confirmation-item" aria-labelledby="order-item-{{ $item->id }}">
                        <div class="checkout-item-info">
                            <div @class(['history-item' => $history ?? false])>
                                @if ($history ?? false)
                                    @include('client.partials.history-item-photo', ['item' => $item])
                                @endif
                                <div>
                                    <h3 id="order-item-{{ $item->id }}">{{ $item->name }}</h3>
                                    <p>₱{{ number_format($item->unit_price_cents / 100, 2) }} per {{ strtolower($item->base_unit) }}</p>
                                    <p>Quantity {{ number_format($item->quantity) }}</p>
                                </div>
                            </div>
                        </div>
                        <div class="checkout-line-total">
                            <span class="visually-hidden">Line total</span>
                            <strong>₱{{ number_format($item->subtotal_cents / 100, 2) }}</strong>
                        </div>
                    </article>
                @endforeach

                @if (($history ?? false) && ($delivery || $order->payment))
                    <section class="checkout-summary order-receipts" aria-label="Transaction details">
                        @if ($delivery)
                            <h2>Delivery <span>{{ $delivery->status }}</span></h2>
                            @if ($delivery->status === 'Delivered')
                                <p>Received by {{ $delivery->recipient_name }}</p>
                                @if ($delivery->delivered_at)
                                    <p>{{ $delivery->delivered_at->timezone('Asia/Manila')->format('M j, Y · g:i A') }} PHT</p>
                                @endif
                            @endif
                        @endif
                        @if ($payment = $order->payment)
                            <h2>Payment <span @class(['is-pending' => $payment->status === 'Pending'])>{{ match ($payment->status) {
                                'Pending' => 'Pending Verification',
                                'Confirmed' => 'Paid',
                                default => $payment->status,
                            } }}</span></h2>
                            <p>{{ $payment->method }} · ₱{{ number_format($payment->amount_cents / 100, 2) }}</p>
                            @if ($payment->reference)
                                <p>Reference {{ $payment->reference }}</p>
                            @endif
                        @endif
                        @if ($photos)
                            <div class="order-proof-photos">
                                @foreach ($photos as $type => $url)
                                    <figure>
                                        <figcaption>Proof of {{ ucfirst($type) }}</figcaption>
                                        <img src="{{ $url }}" alt="Proof of {{ ucfirst($type) }}" width="144" height="136">
                                    </figure>
                                @endforeach
                            </div>
                        @endif
                    </section>
                @endif
            </section>

            <aside class="checkout-summary" aria-labelledby="order-summary">
                <h2 id="order-summary">Order summary</h2>
                <p>{{ $order->method }}</p>
                @if ($order->method === 'Delivery')
                    <p class="checkout-confirmation-address">{{ $order->address }}</p>
                @endif
                <div class="checkout-totals">
                    <dl>
                        <div><dt>Item subtotal</dt><dd>₱{{ number_format($order->subtotal_cents / 100, 2) }}</dd></div>
                        @if ($order->method === 'Delivery')
                            <div><dt>Delivery fee</dt><dd>₱{{ number_format($order->fee_cents / 100, 2) }}</dd></div>
                        @endif
                        <div class="checkout-final-total"><dt>Order total</dt><dd>₱{{ number_format($order->total_cents / 100, 2) }}</dd></div>
                    </dl>
                </div>
            </aside>
        </div>
    </section>
@endsection
