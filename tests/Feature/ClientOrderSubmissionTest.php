<?php

namespace Tests\Feature;

use App\Models\Flower;
use App\Models\InventoryReservation;
use App\Models\Order;
use App\Models\User;
use App\Services\ClientService;
use App\Services\OrderService;
use App\Support\AccountSession;
use App\Support\CheckoutSession;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class ClientOrderSubmissionTest extends TestCase
{
    private User $customer;

    private Flower $rose;

    private Flower $bouquet;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'database.default' => 'client_order_test',
            'database.connections.client_order_test' => ['driver' => 'sqlite', 'database' => ':memory:'],
            'session.driver' => 'array',
            'cache.default' => 'array',
            'hashing.bcrypt.rounds' => 4,
        ]);

        $this->artisan('migrate', ['--database' => 'client_order_test'])->assertSuccessful();
        $this->withoutVite();
        $this->customer = $this->customer();
        $this->rose = $this->stockProduct('Red Rose', 'Stem', 5000);
        $this->bouquet = $this->stockProduct('Garden Bouquet', 'Bouquet', 80000);
        $this->withSession([
            CheckoutSession::CART => [$this->rose->id => 3, $this->bouquet->id => 1],
            CheckoutSession::SELECTION => [$this->rose->id],
        ]);
    }

    public function test_removing_a_selected_flower_updates_the_signed_in_customers_cart_and_checkout(): void
    {
        $this->signIn($this->customer);
        $this->postJson(route('client.cart.selection'), ['selected' => [$this->rose->id, $this->bouquet->id]])
            ->assertNoContent();
        $this->review();

        $this->post(route('client.cart.remove', $this->rose), ['_method' => 'DELETE'])
            ->assertRedirect(route('client.cart'))
            ->assertSessionHas(CheckoutSession::CART, [$this->bouquet->id => 1])
            ->assertSessionHas(CheckoutSession::SELECTION, [$this->bouquet->id]);

        $this->get(route('client.cart'))->assertOk()
            ->assertSeeTextInOrder(['Item removed.', 'Garden Bouquet', 'Selected subtotal', '₱800.00', 'Review checkout (1 item)'])
            ->assertDontSeeText('Red Rose');
        $this->get(route('client.cart'))->assertOk()->assertDontSeeText('Red Rose');
        $this->get(route('client.checkout'))->assertOk()
            ->assertSeeTextInOrder(['Garden Bouquet', 'Item subtotal', '₱800.00'])
            ->assertDontSeeText('Red Rose');

        $this->assertDatabaseHas('inventory_batches', ['flower_id' => $this->rose->id, 'remaining_quantity' => 5]);
        $this->assertDatabaseCount('inventory_reservations', 0);
    }

    public function test_customer_submits_only_checked_items_and_replays_the_same_order_after_cart_clear(): void
    {
        $this->signIn($this->customer);
        $key = $this->review();
        $this->assertSame($key, $this->review());

        $this->post(route('client.checkout.store'), [
            'request_key' => $key, 'client_id' => 999, 'total_cents' => 1,
            'items' => [['flower_id' => $this->bouquet->id, 'quantity' => 20]],
        ])->assertRedirect()->assertSessionHas(CheckoutSession::CART, [$this->bouquet->id => 1])
            ->assertSessionHas(CheckoutSession::SELECTION, []);

        $order = Order::sole();
        $confirmation = route('client.orders.confirmation', $order);
        $this->assertSame($this->customer->clientProfile->id, $order->client_id);
        $this->assertSame('Pending', $order->status);
        $this->assertSame('Customer Pickup', $order->method);
        $this->assertSame(15000, $order->total_cents);
        $this->assertSame(3, $order->items()->sole()->quantity);
        $this->assertSame($this->rose->id, (int) $order->items()->sole()->flower_id);

        $this->post(route('client.cart.add', $this->rose), ['quantity' => 1])->assertRedirect();
        $this->post(route('client.checkout.store'), ['request_key' => $key])->assertRedirect($confirmation)
            ->assertSessionHas(CheckoutSession::CART, [$this->bouquet->id => 1, $this->rose->id => 1]);

        for ($visit = 0; $visit < 2; $visit++) {
            $this->get($confirmation)->assertOk()
                ->assertSeeTextInOrder([$order->code, 'Pending confirmation', 'Red Rose', 'Quantity 3', 'Customer Pickup', 'Order total', '₱150.00'])
                ->assertSee('shop-footer-featured', false)
                ->assertDontSeeText('Garden Bouquet');
        }

        $this->assertDatabaseCount('orders', 1);
        $this->assertDatabaseCount('order_histories', 1);
        $this->assertDatabaseHas('order_histories', ['order_id' => $order->id, 'actor_id' => $this->customer->id]);
        $this->assertDatabaseCount('order_payments', 0);
        $this->assertDatabaseCount('inventory_reservations', 1);
        $this->assertDatabaseHas('inventory_reservations', [
            'flower_id' => $this->rose->id, 'reference' => $order->code, 'quantity' => 3, 'status' => 'Active',
        ]);
        $this->assertDatabaseHas('audit_events', [
            'record_type' => InventoryReservation::class, 'record_id' => InventoryReservation::sole()->id,
            'action' => 'Created', 'actor_id' => $this->customer->id,
        ]);
        $this->assertDatabaseCount('inventory_movements', 0);
        $this->assertDatabaseHas('inventory_batches', ['flower_id' => $this->rose->id, 'remaining_quantity' => 5]);

        $this->signIn($this->customer());
        $this->get($confirmation)->assertNotFound();

        $admin = User::factory()->create(['role' => User::ROLE_ADMIN, 'is_active' => true, 'must_change_password' => false]);
        $this->signIn($admin);
        $this->getJson(route('supplier.orders.data'))->assertOk()
            ->assertJsonPath('data.0.id', $order->code)
            ->assertJsonPath('data.0.status', 'Pending');
        $this->getJson(route('supplier.inventory.data'))->assertOk()
            ->assertJsonPath('data.flowers.0.onHand', 5)
            ->assertJsonPath('data.flowers.0.reserved', 3)
            ->assertJsonPath('data.flowers.0.available', 2);
    }

    public function test_retry_recovers_when_the_order_was_committed_before_the_session_was_saved(): void
    {
        $this->signIn($this->customer);
        $key = $this->review();
        $order = app(OrderService::class)->store([
            'request_key' => $key, 'client_id' => $this->customer->clientProfile->id,
            'method' => 'Customer Pickup', 'items' => [['flower_id' => $this->rose->id, 'quantity' => 3]],
        ], $this->customer, reviewedTotal: 15000);

        $this->assertSame(3, session(CheckoutSession::CART)[$this->rose->id]);

        $confirmation = route('client.orders.confirmation', $order);
        $this->post(route('client.checkout.store'), ['request_key' => $key])->assertRedirect($confirmation)
            ->assertSessionHas(CheckoutSession::CART, [$this->bouquet->id => 1]);
        $this->post(route('client.checkout.store'), ['request_key' => $key])->assertRedirect($confirmation)
            ->assertSessionHas(CheckoutSession::SELECTION, []);
        $this->assertDatabaseCount('orders', 1);
    }

    public function test_price_change_requires_new_confirmation_and_preserves_the_cart(): void
    {
        $this->signIn($this->customer);
        $key = $this->review();
        DB::table('flower_prices')->where('flower_id', $this->rose->id)->update(['price_cents' => 6500]);

        $this->post(route('client.checkout.store'), ['request_key' => $key])
            ->assertRedirect(route('client.checkout'))
            ->assertSessionHasErrors(['review_total' => 'Your order total changed to ₱195.00. Review it and confirm again.'])
            ->assertSessionHas(CheckoutSession::CART, [$this->rose->id => 3, $this->bouquet->id => 1])
            ->assertSessionHas(CheckoutSession::SELECTION, [$this->rose->id]);
        $fresh = $this->get(route('client.checkout'))->assertOk()
            ->assertSeeTextInOrder(['Pickup total', '₱195.00', 'Place order']);
        $newKey = $fresh->viewData('reviewKey');
        $this->assertNotSame($key, $newKey);

        $this->post(route('client.checkout.store'), ['request_key' => $key])
            ->assertRedirect(route('client.checkout'))->assertSessionHasErrors('checkout');
        $this->assertDatabaseCount('orders', 0);

        $this->post(route('client.checkout.store'), ['request_key' => $newKey])->assertRedirect();
        $this->assertSame(19500, Order::sole()->total_cents);
    }

    public function test_stale_stock_identifies_the_flower_and_stale_selection_does_not_place_an_order(): void
    {
        $this->signIn($this->customer);
        $key = $this->review();
        $otherCustomer = $this->customer();
        app(OrderService::class)->store([
            'request_key' => (string) Str::uuid(), 'client_id' => $otherCustomer->clientProfile->id,
            'method' => 'Customer Pickup', 'items' => [['flower_id' => $this->rose->id, 'quantity' => 3]],
        ], $otherCustomer, reviewedTotal: 15000);

        $this->post(route('client.checkout.store'), ['request_key' => $key])
            ->assertRedirect(route('client.checkout'))
            ->assertSessionHasErrors(['items' => 'Red Rose has 2 stems available. Update your cart and try again.'])
            ->assertSessionHas(CheckoutSession::CART, [$this->rose->id => 3, $this->bouquet->id => 1])
            ->assertSessionHas(CheckoutSession::SELECTION, [$this->rose->id]);
        $this->get(route('client.catalog', ['q' => 'Red Rose']))->assertOk()->assertSeeText('2 stems available');
        $this->get(route('client.product', $this->rose))->assertOk()->assertSeeText('2 stems available');
        $this->get(route('client.cart'))->assertOk()->assertSeeText('Only 2 stems are available');
        $this->get(route('client.checkout'))->assertOk()->assertSeeText('Only 2 stems are available')->assertDontSeeText('Place order');
        $this->assertDatabaseCount('orders', 1);
        $this->assertDatabaseCount('inventory_reservations', 1);

        $this->postJson(route('client.cart.selection'), ['selected' => [$this->bouquet->id]])->assertNoContent();
        $bouquetKey = $this->review();
        $this->putJson(route('client.cart.update', $this->bouquet), ['quantity' => 2])->assertOk();
        $this->post(route('client.checkout.store'), ['request_key' => $bouquetKey])
            ->assertRedirect(route('client.checkout'))->assertSessionHasErrors('checkout');
        $this->assertDatabaseCount('orders', 1);

        $this->post(route('client.checkout.store'), ['request_key' => $this->review()])->assertRedirect()
            ->assertSessionHas(CheckoutSession::CART, [$this->rose->id => 3]);
        $this->assertSame(160000, Order::where('client_id', $this->customer->clientProfile->id)->sole()->total_cents);
    }

    public function test_delivery_requires_address_and_reconfirmation_when_the_fee_changes(): void
    {
        $this->signIn($this->customer);
        DB::table('delivery_fee_settings')->update(['fee_cents' => 3000]);
        $checkout = route('client.checkout', ['method' => 'delivery']);
        $key = $this->review('delivery');
        $this->post(route('client.checkout.store'), ['request_key' => $key, 'address' => ' '])
            ->assertRedirect($checkout)->assertSessionHasErrors('address');

        DB::table('delivery_fee_settings')->update(['fee_cents' => null]);
        $this->post(route('client.checkout.store'), ['request_key' => $key, 'address' => 'Sampaloc, Manila'])
            ->assertRedirect($checkout)->assertSessionHasErrors('method');

        $admin = User::factory()->create(['role' => User::ROLE_ADMIN, 'is_active' => true, 'must_change_password' => false]);
        $this->signIn($admin);
        $this->put(route('supplier.deliveries.fee-settings.update'), ['delivery_fee' => '45.50'])
            ->assertRedirect(route('supplier.deliveries'));
        $this->getJson(route('supplier.orders.data'))->assertOk()->assertJsonPath('deliveryFeeCents', 4550);
        $this->signIn($this->customer);
        $this->post(route('client.checkout.store'), ['request_key' => $key, 'address' => 'Sampaloc, Manila'])
            ->assertRedirect($checkout)
            ->assertSessionHasErrors(['review_total' => 'Your order total changed to ₱195.50. Review it and confirm again.'])
            ->assertSessionHas(CheckoutSession::CART.'.'.$this->rose->id, 3);
        $this->assertDatabaseCount('orders', 0);
        $this->get($checkout)->assertOk()->assertSeeTextInOrder(['Delivery fee', '₱45.50', 'Delivery total', '₱195.50', 'Delivery address'])
            ->assertSeeText('Sampaloc, Manila');

        $this->post(route('client.checkout.store'), ['request_key' => $this->review('delivery'), 'address' => 'New address, Manila'])
            ->assertRedirect()
            ->assertSessionHas(CheckoutSession::CART, [$this->bouquet->id => 1]);
        $order = Order::sole();
        $this->assertSame('New address, Manila', $order->address);
        $this->assertSame(4550, $order->fee_cents);

        $clients = app(ClientService::class);
        $profile = $this->customer->clientProfile;
        $clients->update($profile, [...$clients->row($profile), 'address' => 'Corrected account address, Manila']);
        $this->signIn($this->customer->fresh());
        $this->get(route('client.profile'))->assertOk()->assertSeeText('Corrected account address, Manila');
        $this->get(route('client.orders.confirmation', $order))->assertOk()
            ->assertSeeTextInOrder(['Delivery', 'New address, Manila', 'Delivery fee', '₱45.50', 'Order total', '₱195.50']);
    }

    public function test_delivery_fee_change_requires_review_even_when_the_total_stays_the_same(): void
    {
        $this->signIn($this->customer);
        DB::table('delivery_fee_settings')->update(['fee_cents' => 3000]);
        $key = $this->review('delivery');
        DB::table('delivery_fee_settings')->update(['fee_cents' => 4500]);
        DB::table('flower_prices')->where('flower_id', $this->rose->id)->update(['price_cents' => 4500]);

        $this->post(route('client.checkout.store'), ['request_key' => $key, 'address' => 'Sampaloc, Manila'])
            ->assertRedirect(route('client.checkout', ['method' => 'delivery']))
            ->assertSessionHasErrors(['review_total' => 'Your delivery fee changed. Review your order and confirm again.']);
        $this->assertDatabaseCount('orders', 0);
        $this->assertNotSame($key, $this->review('delivery'));
    }

    public function test_only_an_eligible_customer_can_submit_checkout(): void
    {
        $this->get(route('client.checkout'))->assertOk()->assertSeeText('Sign in to continue')->assertDontSeeText('Place order');
        $this->post(route('client.checkout.store'))->assertRedirect(route('client.login'));

        $staff = User::factory()->create(['role' => User::ROLE_SUPPLIER, 'is_active' => true, 'must_change_password' => false]);
        $this->signIn($staff);
        $this->post(route('client.checkout.store'))->assertForbidden();

        $unlinked = User::factory()->create(['role' => User::ROLE_CLIENT, 'is_active' => true, 'must_change_password' => false]);
        $this->signIn($unlinked);
        $this->post(route('client.checkout.store'))->assertRedirect(route('client.login'));

        $this->customer->forceFill(['must_change_password' => true])->save();
        $this->signIn($this->customer);
        $this->post(route('client.checkout.store'))->assertRedirect(route('password.change'));

        $this->customer->forceFill(['is_active' => false])->save();
        $this->signIn($this->customer);
        $this->post(route('client.checkout.store'))->assertRedirect(route('client.login'));
        $this->assertDatabaseCount('orders', 0);
    }

    public function test_history_uses_current_status_saved_prices_and_customer_ownership(): void
    {
        $this->get(route('client.orders'))->assertRedirect(route('client.login'));
        $this->signIn($this->customer);
        $this->get(route('client.orders'))->assertSeeText('You haven’t placed an order yet')->assertSeeText('Browse flowers');
        $this->post(route('client.checkout.store'), ['request_key' => $this->review()])->assertRedirect();
        $order = Order::sole();
        $detail = route('client.orders.show', $order);
        $this->get(route('client.orders.confirmation', $order))->assertSee('href="'.route('client.orders').'"', false);
        $history = $this->get(route('client.orders'))->assertOk()->assertSeeText('Pending')->assertSeeText('₱150.00')->assertSee($detail);
        $this->assertSame(1, $history->viewData('orders')->total());
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $service = app(OrderService::class);
        $service->action($order, ['status' => 'Confirmed', 'version' => $service->row($order, $admin)['version']], $admin);
        DB::table('flower_prices')->where('flower_id', $this->rose->id)->update(['price_cents' => 9000]);
        $this->get(route('client.orders'))->assertSeeText('Confirmed')->assertSeeText('₱150.00')->assertSee('shop-footer-nav');
        $this->get($detail)->assertOk()->assertSeeTextInOrder(['Confirmed', 'Red Rose', '₱50.00', 'Quantity 3', '₱150.00'])
            ->assertSee('shop-footer-nav')->assertDontSeeText('₱90.00');
        $this->signIn($this->customer());
        $this->get(route('client.orders'))->assertDontSeeText($order->code)->assertSeeText('You haven’t placed an order yet');
        $this->get($detail)->assertNotFound();
    }

    public function test_staff_orders_are_paginated_by_purchase_date_and_id_with_philippine_dates(): void
    {
        $flower = $this->stockProduct('White Rose', 'Stem', 5000, 11);
        $staff = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $service = app(OrderService::class);
        $ids = [];
        for ($i = 0; $i < 11; $i++) {
            $order = $service->store([
                'request_key' => (string) Str::uuid(),
                'client_id' => $this->customer->clientProfile->id, 'method' => 'Customer Pickup',
                'items' => [['flower_id' => $flower->id, 'quantity' => 1]],
            ], $staff);
            $order->created_at = Carbon::parse($i === 0 ? '2026-11-21 18:00 UTC' : '2026-11-20 18:00 UTC')->setTimezone(config('app.timezone'));
            $order->save();
            $ids[] = $order->id;
        }
        $this->signIn($this->customer);
        $page = $this->get(route('client.orders', ['q' => 'White Rose', 'status' => 'Pending']))
            ->assertOk()->assertSeeText('Nov 22, 2026 · 2:00 AM PHT')->viewData('orders');
        $this->assertSame([$ids[0], ...array_reverse(array_slice($ids, 2))], $page->pluck('id')->all());
        $next = $this->get($page->nextPageUrl())->assertOk()->assertSee('value="White Rose"', false)
            ->assertSee('value="Pending" selected', false)->viewData('orders');
        $this->assertSame([$ids[1]], $next->pluck('id')->all());

        $tracking = $this->get(route('client.tracking', ['q' => 'White Rose', 'status' => 'Pending']))->assertOk()->viewData('orders');
        $this->assertSame([$ids[0], ...array_reverse(array_slice($ids, 2))], $tracking->pluck('id')->all());
        $trackingNext = $this->get($tracking->nextPageUrl())->assertOk()->assertSee('value="White Rose"', false)
            ->assertSee('value="Pending" selected', false)->viewData('orders');
        $this->assertSame([$ids[1]], $trackingNext->pluck('id')->all());
    }

    public function test_only_the_order_owner_can_view_the_two_private_proofs(): void
    {
        $this->signIn($this->customer);
        DB::table('delivery_fee_settings')->update(['fee_cents' => 3000]);
        $this->post(route('client.checkout.store'), [
            'request_key' => $this->review('delivery'), 'address' => 'Sampaloc, Manila',
        ])->assertRedirect();
        $order = Order::sole();
        $disk = Storage::fake('local');
        $disk->put('delivery-proofs/flower.png', 'delivery image');
        $disk->put('payment-proofs/receipt.png', 'payment image');
        DB::table('deliveries')->insert([
            'order_id' => $order->id, 'code' => 'DEL-001', 'status' => 'Delivered',
            'proof_path' => 'delivery-proofs/flower.png', 'recipient_name' => 'Rose Garcia',
            'delivered_at' => '2026-12-28 05:30:00', 'remarks' => 'Internal delivery note',
        ]);
        $payment = $order->payment()->create([
            'code' => 'PAY-001', 'method' => 'GCash', 'reference' => 'GC-123',
            'amount_cents' => $order->total_cents, 'status' => 'Pending', 'remarks' => 'Internal payment note',
        ]);
        DB::table('finance_operations')->insert([
            'request_key' => (string) Str::uuid(), 'request_hash' => str_repeat('a', 64),
            'kind' => 'delivery_payment', 'order_id' => $order->id, 'payment_id' => $payment->id,
            'metadata' => json_encode(['proof_path' => 'payment-proofs/receipt.png']),
        ]);
        $details = route('client.orders.show', $order);
        $deliveryUrl = route('client.orders.proof', [$order, 'delivery']);
        $paymentUrl = route('client.orders.proof', [$order, 'payment']);
        $this->get($details)->assertOk()->assertSee($deliveryUrl)->assertSee($paymentUrl)
            ->assertSeeText('Pending Verification')->assertSeeText('Rose Garcia')->assertSeeText('1:30 PM')
            ->assertSeeText('GC-123')->assertDontSee('receipt.png')->assertDontSee('flower.png')
            ->assertDontSeeText('Internal payment note')->assertDontSeeText('Internal delivery note');
        $this->assertSame('delivery image', $this->get($deliveryUrl)->assertOk()->streamedContent());
        $this->assertSame('payment image', $this->get($paymentUrl)->assertOk()->streamedContent());
        $payment->update(['status' => 'Confirmed']);
        $this->get($details)->assertSeeText('Paid')->assertSee($paymentUrl);
        $this->signIn($this->customer());
        $this->get($details)->assertNotFound();
        $this->get($deliveryUrl)->assertNotFound();
        $this->get($paymentUrl)->assertNotFound();
    }

    public function test_customer_payment_history_keeps_original_payment_and_scopes_receipt_access(): void
    {
        $this->signIn($this->customer);
        $this->withSession([CheckoutSession::CART => [$this->bouquet->id => 1], CheckoutSession::SELECTION => [$this->bouquet->id]]);
        $this->post(route('client.checkout.store'), ['request_key' => $this->review()])->assertRedirect();
        $order = Order::sole();
        $url = route('client.payments');
        $this->get($url)->assertOk()->assertSeeText('No payments recorded yet')->assertSee(route('client.orders'));
        $payment = $order->payment()->create(['code' => 'PAY-001', 'method' => 'Cash', 'amount_cents' => 80000,
            'status' => 'Pending', 'remarks' => 'Private staff note']);
        $receipt = route('client.orders.show', $order);
        $this->get($receipt)->assertOk()->assertDontSeeText("Proof of Payment");
        $this->get(route("client.orders.proof", [$order, "payment"]))->assertNotFound();
        $this->get($url)->assertOk()->assertSee($receipt)->assertSeeText($order->code)->assertSeeText('₱800.00')
            ->assertSeeText('Pending confirmation')->assertDontSeeText('Private staff note');
        $payment->update(['status' => 'Confirmed']);
        $this->get($url)->assertSeeText('Confirmed')->assertDontSeeText('Pending confirmation');
        $payment->update(['status' => 'Refunded']);
        $this->travelTo(Carbon::parse('2026-11-21 18:00 UTC'));
        $payment->refunds()->create(['code' => 'REF-001', 'amount_cents' => 25000, 'reason' => 'Private refund reason',
            'actor_id' => $this->customer->id, 'actor_name' => 'Private actor']);
        $this->get($url)->assertSeeTextInOrder(['₱800.00', 'Refunded', '₱250.00', 'Nov 22, 2026 · 2:00 AM PHT'])
            ->assertDontSeeText('Private refund reason')->assertDontSeeText('Private actor')->assertViewHas('payments', fn ($rows) => $rows->total() === 1);
        $this->signIn($this->customer());
        $this->get($url)->assertSeeText('No payments recorded yet')->assertDontSee($receipt);
        $this->get($receipt)->assertNotFound();
    }

    public function test_payments_for_staff_orders_paginate_by_payment_date_then_id(): void
    {
        $flower = $this->stockProduct('White Rose', 'Stem', 5000, 11);
        $staff = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $ids = [];
        for ($i = 0; $i < 11; $i++) {
            $order = app(OrderService::class)->store(['request_key' => (string) Str::uuid(),
                'client_id' => $this->customer->clientProfile->id, 'method' => 'Customer Pickup',
                'items' => [['flower_id' => $flower->id, 'quantity' => 1]]], $staff);
            $payment = $order->payment()->create(['code' => 'PAY-'.$i, 'amount_cents' => 5000, 'method' => 'Cash', 'status' => 'Pending']);
            $payment->created_at = $i === 0 ? today() : today()->subDay();
            $payment->save();
            $ids[] = $payment->id;
        }
        $this->signIn($this->customer);
        $page = $this->get(route('client.payments', ['q' => 'PAY-', 'status' => 'Pending']))->assertOk()->viewData('payments');
        $this->assertSame([$ids[0], ...array_reverse(array_slice($ids, 2))], $page->pluck('id')->all());
        $next = $this->get($page->nextPageUrl())->assertOk()->assertSee('value="PAY-"', false)
            ->assertSee('value="Pending" selected', false)->viewData('payments');
        $this->assertSame([$ids[1]], $next->pluck('id')->all());
    }

    public function test_history_search_shows_all_ordered_products_and_only_owned_records(): void
    {
        Storage::fake('public');
        Storage::disk('public')->put('flowers/red-rose.webp', 'flower photo');
        $this->rose->update(['image_path' => 'flowers/red-rose.webp']);
        $this->bouquet->update(['image_path' => 'flowers/missing.webp']);
        $staff = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $service = app(OrderService::class);
        $order = $service->store([
            'request_key' => (string) Str::uuid(),
            'client_id' => $this->customer->clientProfile->id,
            'method' => 'Customer Pickup',
            'items' => [
                ['flower_id' => $this->rose->id, 'quantity' => 3],
                ['flower_id' => $this->bouquet->id, 'quantity' => 1],
            ],
        ], $staff);
        $order->payment()->create(['code' => 'PAY-OWN', 'reference' => 'GCASH_123', 'method' => 'GCash', 'amount_cents' => 95000, 'status' => 'Confirmed']);
        $otherOrder = $service->store([
            'request_key' => (string) Str::uuid(),
            'client_id' => $this->customer()->clientProfile->id,
            'method' => 'Customer Pickup',
            'items' => [['flower_id' => $this->rose->id, 'quantity' => 1]],
        ], $staff);
        $otherOrder->payment()->create(['code' => 'PAY-OTHER', 'reference' => 'GCASH_123', 'method' => 'GCash', 'amount_cents' => 5000, 'status' => 'Confirmed']);
        $this->rose->update(['name' => 'Renamed Rose']);
        $this->signIn($this->customer);

        foreach (['client.orders' => 'Pending', 'client.tracking' => 'Pending', 'client.payments' => 'Confirmed'] as $route => $status) {
            $this->get(route($route, ['q' => 'red rose', 'status' => $status]))->assertOk()
                ->assertSeeText($order->code)->assertDontSeeText($otherOrder->code)
                ->assertSeeTextInOrder(['Red Rose', 'Quantity 3', 'Garden Bouquet', 'Quantity 1'])
                ->assertSee(Storage::disk('public')->url('flowers/red-rose.webp'))
                ->assertSeeText('Photo unavailable')->assertDontSee('flowers/missing.webp')
                ->assertSee('href="'.route($route).'">Clear filters', false);
            $this->get(route($route, ['q' => $order->code]))->assertOk()->assertSeeText('Garden Bouquet');
        }

        $this->get(route('client.payments', ['q' => 'gcash_123', 'status' => 'Confirmed']))->assertOk()
            ->assertSeeText('PAY-OWN')->assertDontSeeText('PAY-OTHER');
        $this->get(route('client.payments', ['q' => 'gcash%123']))->assertOk()->assertSeeText('No payments match your filters.');
        $this->get(route('client.payments', ['q' => 'PAY-OWN', 'status' => 'Refunded']))->assertOk()
            ->assertSeeText('No payments match your filters.')->assertDontSeeText($order->code);
        $this->get(route('client.orders', ['q' => 'red rose', 'status' => 'Completed']))->assertOk()
            ->assertSeeText('No orders match your filters.')->assertDontSeeText($order->code);
    }

    private function review(?string $method = null): string
    {
        $url = route('client.checkout', $method === null ? [] : ['method' => $method]);
        $response = $this->get($url)->assertOk()->assertSeeText('Place order');
        $key = $response->viewData('reviewKey');
        $response->assertSee('name="request_key" value="'.$key.'"', false);

        return $key;
    }

    public function test_tracking_scopes_both_entry_points_and_handles_pickup_without_history(): void
    {
        $this->signIn($this->customer);
        $this->get(route('client.tracking'))->assertOk()->assertSeeText('Browse flowers');
        $this->post(route('client.checkout.store'), ['request_key' => $this->review()])->assertRedirect();
        $order = Order::sole();
        $url = route('client.tracking', $order);
        $this->get(route('client.orders.show', $order))->assertSee($url);
        $this->get(route('client.tracking'))->assertSee($url);
        $order->histories()->delete();
        $order->update(['status' => 'Ready for Pickup']);
        $this->get($url)->assertOk()->assertSeeText('Get directions')->assertSeeText('Barangay 471')->assertDontSeeText('Fulfillment updates');
        $order->update(['status' => 'Completed']);
        $this->get($url)->assertOk()->assertSeeText('Completed')->assertDontSeeText('Get directions');
        $this->signIn($this->customer());
        $this->get(route('client.tracking'))->assertDontSeeText($order->code);
        $this->get($url)->assertNotFound();
    }

    private function signIn(User $user): void
    {
        $this->actingAs($user)->withSession([AccountSession::KEY => AccountSession::signature($user)]);
    }

    private function customer(): User
    {
        $identity = User::factory()->make();
        $client = app(ClientService::class)->store([
            'name' => $identity->name, 'email' => $identity->email, 'password' => 'Temporary-flower-password!',
            'phone' => '09171234567', 'address' => 'Sampaloc, Manila', 'status' => 'Active',
        ]);
        $client->user->forceFill(['must_change_password' => false])->save();

        return $client->user;
    }

    private function stockProduct(string $name, string $type, int $price, int $quantity = 5): Flower
    {
        $flower = Flower::create([
            'code' => str_replace(' ', '-', $name), 'name' => $name, 'product_type' => $type,
            'category' => 'Roses', 'status' => 'Active', 'description' => $name,
        ]);
        DB::table('flower_prices')->insert(['flower_id' => $flower->id, 'price_cents' => $price]);
        DB::table('inventory_batches')->insert([
            'flower_id' => $flower->id, 'code' => 'BAT-'.$flower->id,
            'received_date' => '2026-11-01', 'received_quantity' => $quantity,
            'receiving_unit' => $type, 'conversion_factor' => 1, 'initial_quantity' => $quantity, 'remaining_quantity' => $quantity,
        ]);

        return $flower;
    }
}
