<?php

namespace Tests\Feature;

use App\Http\Requests\RegisterOutletRequest;
use App\Http\Requests\SetCreditLimitRequest;
use App\Http\Requests\StorePaymentRequest;
use App\Http\Requests\UpdateDeliveryStatusRequest;
use App\Http\Requests\UpdateSettingsRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Validator;
use Tests\TestCase;

/**
 * Compensating validation for laravel/framework 11.x advisories whose upstream fix needs a major upgrade (BD-10):
 * GHSA-cvfq-f547-rv2g (email), GHSA-h84h-g58v-xg2h (decimal), GHSA-f3ph-5p6j-34xr (nested sometimes), GHSA-h2hg-mfj4-rg7q (loose in).
 * They bound the input BEFORE the vulnerable rule runs and keep the accepted values unchanged.
 */
class AdvisoryHardeningValidationTest extends TestCase
{
    use RefreshDatabase;

    public function test_an_oversized_email_is_rejected_by_length_before_the_email_rule_runs(): void
    {
        $long = str_repeat('a', 300) . '@' . str_repeat("\u{00E9}", 60) . '.example';

        $register = Validator::make(['email' => $long], ['email' => (new RegisterOutletRequest)->rules()['email']]);
        $this->assertTrue($register->fails());
        $this->assertArrayHasKey('Max', $register->failed()['email']);
        $this->assertArrayNotHasKey('Email', $register->failed()['email'], 'bail must stop before the email rule');

        $this->postJson('/api/auth/login', ['email' => $long, 'password' => 'x'])->assertStatus(422)->assertJsonValidationErrors('email');
    }

    public function test_decimal_inputs_keep_their_accepted_values_and_reject_pathological_strings_before_decimal_runs(): void
    {
        $rules = ['amount' => (new StorePaymentRequest)->rules()['amount'], 'limit' => (new SetCreditLimitRequest)->rules()['limit_amount']];

        foreach (['100', '100.5', '100.50', 1000, 12.5, '0.01', '.5'] as $ok) {
            $this->assertFalse(Validator::make(['amount' => $ok], ['amount' => $rules['amount']])->fails(), 'accepted: ' . $ok);
        }
        foreach (['100.555', '-5', '0', 'abc', '1e3'] as $bad) {
            $this->assertTrue(Validator::make(['amount' => $bad], ['amount' => $rules['amount']])->fails(), 'rejected: ' . $bad);
        }

        $pathological = str_repeat('0', 200000) . '1';
        $started = microtime(true);
        $v = Validator::make(['amount' => $pathological, 'limit' => $pathological], ['amount' => $rules['amount'], 'limit' => $rules['limit']]);
        $this->assertTrue($v->fails());
        $this->assertArrayNotHasKey('Decimal', $v->failed()['amount'] ?? [], 'the bounded regex must reject it before decimal runs');
        $this->assertLessThan(1.0, microtime(true) - $started, 'rejection must be linear, not quadratic');
    }

    public function test_receipt_paper_uses_strict_comparison(): void
    {
        $rules = (new UpdateSettingsRequest)->rules()['receipt_default_paper'];
        foreach (['a4', '80', '58'] as $ok) {
            $this->assertFalse(Validator::make(['receipt_default_paper' => $ok], ['receipt_default_paper' => $rules])->fails(), $ok);
        }
        foreach (['080', '80.0', '8e1', ' 80', 'A4', 80, true] as $bad) {
            $this->assertTrue(Validator::make(['receipt_default_paper' => $bad], ['receipt_default_paper' => $rules])->fails(), 'rejected: ' . var_export($bad, true));
        }
    }

    public function test_nested_proof_of_delivery_urls_are_validated_even_for_the_missing_sentinel(): void
    {
        $rules = (new UpdateDeliveryStatusRequest)->rules();
        $subset = [
            'proof_of_delivery' => $rules['proof_of_delivery'],
            'proof_of_delivery.photo_url' => $rules['proof_of_delivery.photo_url'],
            'proof_of_delivery.signature_url' => $rules['proof_of_delivery.signature_url'],
        ];

        $this->assertTrue(Validator::make(['proof_of_delivery' => ['photo_url' => '__missing__']], $subset)->fails());
        $this->assertTrue(Validator::make(['proof_of_delivery' => ['signature_url' => 'not a url']], $subset)->fails());
        $this->assertFalse(Validator::make(['proof_of_delivery' => ['photo_url' => 'https://example.test/p.jpg']], $subset)->fails());
        $this->assertFalse(Validator::make([], $subset)->fails(), 'absent optional proof stays valid');
    }
}
