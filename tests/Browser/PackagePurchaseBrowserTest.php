<?php

use App\Models\Package;
use App\Models\User;

test('the purchase confirmation keeps its price while fading out after cancellation', function () {
    $this->actingAs(User::factory()->create());
    Package::factory()->create(['price' => '0.95']);

    $page = visit('/package')
        ->click('Buy')
        ->assertSee('Buying this package will directly deduct $0.95 from your balance.');

    $page->script('window.purchaseMessage = document.querySelector("#modal form p")');

    $page->click('Cancel')
        ->assertMissing('#modal')
        ->assertScript('window.purchaseMessage.textContent', 'Buying this package will directly deduct $0.95 from your balance.')
        ->assertNoJavaScriptErrors();
});
