<?php

namespace Tests\Feature;

use App\Modules\Money\Support\Rules;
use PHPUnit\Framework\TestCase;

// Pure rules: ports of wallet.test.ts / topup.test.ts / bcFunding.test.ts behaviour.
class MoneyRulesTest extends TestCase
{
    public function test_amounts(): void
    {
        $this->assertNull(Rules::validatePaymentAmount(10000));
        $this->assertNull(Rules::validatePaymentAmount(0.01));
        foreach ([0, -1, 10000.01, 1.005, '5', null, NAN] as $bad) {
            $this->assertNotNull(Rules::validatePaymentAmount($bad), var_export($bad, true));
        }
        $this->assertNull(Rules::validateTopUpAmount(50, 100));
        $this->assertNotNull(Rules::validateTopUpAmount(101, 100));
        $this->assertSame('12.50', Rules::dec(12.5));
        $this->assertSame('0.30', Rules::dec(0.1 + 0.2));
    }

    public function test_limits_cannot_limit_themselves_into_nothing(): void
    {
        $ok = ['maxDailyTransfer' => 5000, 'paymentApprovalOver' => 0, 'paymentDailyCap' => 10000];
        $this->assertArrayHasKey('value', Rules::validateLimits($ok));
        foreach ([['maxDailyTransfer' => 0], ['maxDailyTransfer' => 1_000_001], ['paymentApprovalOver' => 100_001], ['paymentApprovalOver' => -1], ['paymentDailyCap' => 0], ['paymentDailyCap' => 0.001]] as $bad) {
            $this->assertArrayHasKey('error', Rules::validateLimits($bad + $ok));
        }
    }

    public function test_reference_codes_and_funding_agency(): void
    {
        $this->assertTrue(Rules::isReferenceCode('W-A1B2C3'));
        foreach (['W-a1b2c3', 'W-A1B2C', 'X-A1B2C3', 'W-A1B2C34', null, 5] as $bad) {
            $this->assertFalse(Rules::isReferenceCode($bad));
        }
        $this->assertSame('a', Rules::pickFundingAgency(['a', 'a'], 'me'));
        $this->assertSame('me', Rules::pickFundingAgency(['a', 'me'], 'me'));
        $this->assertNull(Rules::pickFundingAgency(['a', 'b'], 'me'));
        $this->assertNull(Rules::pickFundingAgency([], 'me'));
    }

    public function test_business_center_parsing(): void
    {
        $bcs = Rules::parseBcList(['list' => [
            ['bc_info' => ['bc_id' => 11, 'name' => 'One'], 'user_role' => 'ADMIN', 'ext_user_role' => ['finance_role' => 'MANAGER']],
            ['bc_id' => '22', 'ext_user_role' => ['finance_role' => 'ANALYST']],
            ['name' => 'no id'],
        ]]);
        $this->assertCount(2, $bcs);
        $this->assertTrue($bcs[0]['canFinance']);
        $this->assertFalse($bcs[1]['canFinance']);
        $this->assertSame([], Rules::parseBcList(null));
        $this->assertSame([$bcs[0]], Rules::scopeBcs($bcs, ['11']));
        $this->assertCount(2, Rules::scopeBcs($bcs, []));

        $a = ['advertiserId' => '1', 'bcId' => 'x'];
        $this->assertSame($a, Rules::resolveOwningBc([$a, ['advertiserId' => '2', 'bcId' => 'x']], '1'));
        $this->assertNull(Rules::resolveOwningBc([$a, ['advertiserId' => '1', 'bcId' => 'y']], '1')); // ambiguous
        $this->assertNull(Rules::resolveOwningBc([$a], '9'));

        $this->assertSame(['x'], Rules::extractList(['list' => ['x']]));
        $this->assertSame(['y'], Rules::extractList(['advertiser_account_list' => ['y']]));
        $row = Rules::parseAdvertiserBalance(['advertiser_id' => 5, 'cash_balance' => '12.5', 'min_transferable_amount' => 2]);
        $this->assertSame([12.5, 2.0, '5'], [$row['balance'], $row['minTransferable'], $row['advertiserId']]);
        $this->assertNull(Rules::parseAdvertiserBalance(['name' => 'x']));
    }

    public function test_fund_amount(): void
    {
        $this->assertNull(Rules::checkFundAmount(10, 100, 5));
        $this->assertNotNull(Rules::checkFundAmount(4, 100, 5));
        $this->assertNotNull(Rules::checkFundAmount(101, 100, null));
        $this->assertNotNull(Rules::checkFundAmount(1.001, 100, null));
        $this->assertNotNull(Rules::checkFundAmount('10', 100, null));
    }
}
