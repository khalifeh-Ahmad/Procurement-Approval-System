<?php

namespace Tests\Feature\ApprovalLevels;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Exceptions;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The demo threshold: which amounts need two approvals, per currency, and what happens when the
 * configuration is wrong or changes later. Tested through the API, not the policy class.
 */
class ApprovalPolicyTest extends TestCase
{
    use BuildsApprovals, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->createPeople();
    }

    /** @return array<string, array{string, string, int}> */
    public static function amounts(): array
    {
        $cases = [];
        foreach (['EUR', 'USD', 'GBP'] as $currency) {
            foreach (['9999.99' => 1, '10000.00' => 2, '10000.01' => 2] as $amount => $levels) {
                $cases["$amount $currency"] = [$currency, (string) $amount, $levels];
            }
        }
        // As strings "9.00" > "10000.00"; as amounts it is not. And the largest amount a quotation holds.
        $cases['9.00 EUR'] = ['EUR', '9.00', 1];
        $cases['9999999999.99 EUR'] = ['EUR', '9999999999.99', 2];

        return $cases;
    }

    #[DataProvider('amounts')]
    public function test_the_amount_decides_the_number_of_levels(string $currency, string $amount, int $levels): void
    {
        $request = $this->quoted($amount, $currency);

        // Before forwarding, the API already says what forwarding will ask for.
        $detail = $this->detail($this->procurement, $request);
        $this->assertSame(['amount' => '10000.00', 'currency' => $currency], $detail['approval_policy']);
        $this->assertSame([$levels], array_column($detail['quotations'], 'approval_levels_if_selected'));

        // The wrong number of Managers is refused, the right number is stored.
        $this->assertInvalid($request, fn () => $this->forward($request, $levels === 2 ? null : $this->beta), ['second_manager_id' => [
            $levels === 2
                ? "A second Manager is required: the amount is at or above $currency 10000.00."
                : 'This amount needs one approval; do not choose a second Manager.',
        ]]);
        $this->forward($request, $levels === 2 ? $this->beta : null)->assertOk();

        $this->assertSame([
            'status' => 'PENDING_APPROVAL',
            'assigned_manager_id' => $this->alpha->id,
            'second_manager_id' => $levels === 2 ? $this->beta->id : null,
            'approval_levels' => $levels,
            'current_approval_level' => 1,
            'approval_threshold' => '10000.00',
        ], $this->approvalRow($request));
    }

    public function test_each_quotation_says_how_many_levels_it_would_need(): void
    {
        $request = $this->quoted('10000.00');
        $this->quotationOn($request, $this->supplier('Cheaper'), '9999.99');

        $this->assertSame([2, 1], array_column($this->detail($this->procurement, $request)['quotations'], 'approval_levels_if_selected'));
    }

    public function test_an_amount_is_compared_with_the_threshold_of_its_own_currency(): void
    {
        config(['procurement.approval_thresholds' => ['EUR' => '5000.00', 'USD' => '20000.00', 'GBP' => '10000.01']]);

        foreach (['EUR' => 2, 'USD' => 1, 'GBP' => 1] as $currency => $levels) {
            $request = $this->quoted('10000.00', $currency);
            $this->forward($request, $levels === 2 ? $this->beta : null)->assertOk();

            $row = $this->approvalRow($request);
            $this->assertSame($levels, $row['approval_levels'], $currency);
            $this->assertSame(config("procurement.approval_thresholds.$currency"), $row['approval_threshold'], $currency);
        }
    }

    public function test_every_supported_currency_has_the_demo_threshold(): void
    {
        $this->assertSame(
            array_fill_keys(config('procurement.currencies'), '10000.00'),
            config('procurement.approval_thresholds'),
        );
    }

    /** @return array<string, array{mixed}> */
    public static function brokenThresholds(): array
    {
        return [
            'missing' => [[]],
            'null' => [['EUR' => null]],
            'empty' => [['EUR' => '']],
            'no decimals' => [['EUR' => '10000']],
            'one decimal' => [['EUR' => '10000.0']],
            'three decimals' => [['EUR' => '10000.000']],
            'thousands separator' => [['EUR' => '10,000.00']],
            'integer' => [['EUR' => 10000]],
            'float' => [['EUR' => 10000.5]],
            'zero' => [['EUR' => '0.00']],
            'negative' => [['EUR' => '-10000.00']],
            'not a number' => [['EUR' => 'none']],
        ];
    }

    #[DataProvider('brokenThresholds')]
    public function test_a_missing_or_malformed_threshold_fails_loudly_and_stores_nothing(array $thresholds): void
    {
        // One amount on each side of the intended threshold: neither may pass as "one level".
        $requests = [$this->quoted('9999.99'), $this->quoted('10000.00')];
        config(['procurement.approval_thresholds' => $thresholds]);
        Exceptions::fake(); // no 500s in the log

        foreach ($requests as $request) {
            $before = $this->stored($request);

            foreach ([null, $this->beta] as $second) {
                $this->forward($request, $second)->assertStatus(500);
            }

            $this->assertSame($before, $this->stored($request), 'Nothing stored');
        }
    }

    public function test_a_later_change_of_the_threshold_does_not_touch_forwarded_requests(): void
    {
        $two = $this->atLevel1('10000.00');
        $one = $this->oneLevel('9999.99');

        config(['procurement.approval_thresholds' => ['EUR' => '99999.00', 'USD' => '99999.00', 'GBP' => '99999.00']]);
        $detail = $this->detail($this->procurement, $two);
        $this->assertSame(['levels' => 2, 'current_level' => 1, 'threshold' => ['amount' => '10000.00', 'currency' => 'EUR'], 'second_manager' => $this->ref($this->beta)], $detail['approval']);
        $this->approve($this->alpha, $two, 1)->assertOk()->assertJsonPath('data.status', 'PENDING_APPROVAL');

        config(['procurement.approval_thresholds' => ['EUR' => '1.00', 'USD' => '1.00', 'GBP' => '1.00']]);
        $this->assertSame(['levels' => 1, 'current_level' => 1, 'threshold' => ['amount' => '10000.00', 'currency' => 'EUR'], 'second_manager' => null], $this->detail($this->procurement, $one)['approval']);
        $this->approve($this->alpha, $one, 1)->assertOk()->assertJsonPath('data.status', 'APPROVED');

        // Only a request forwarded from now on follows the new value.
        $new = $this->quoted('1.00');
        $this->forward($new, $this->beta)->assertOk()->assertJsonPath('data.approval.threshold.amount', '1.00');
    }

    public function test_a_forwarded_request_can_be_read_and_decided_even_if_the_policy_is_broken_later(): void
    {
        $request = $this->atLevel1();
        config(['procurement.approval_thresholds' => []]);

        // Its own threshold is frozen, so the configuration is not consulted any more.
        $this->assertSame('10000.00', $this->detail($this->alpha, $request)['approval']['threshold']['amount']);
        $this->approve($this->alpha, $request, 1)->assertOk();
        $this->approve($this->beta, $request, 2)->assertOk()->assertJsonPath('data.status', 'APPROVED');
    }
}
