<?php

declare(strict_types=1);

/*
 * This file is part of the Thelia package.
 * http://www.thelia.net
 *
 * (c) OpenStudio <info@thelia.net>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace TwigEngine\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Thelia\Core\HttpFoundation\Request;
use Thelia\Core\HttpFoundation\Session\Session;
use Thelia\Core\Template\Parser\ParserResolver;
use Thelia\Core\Template\ParserInterface;
use Thelia\Mailer\LegacyMessagePlaceholders;
use Thelia\Model\Config;
use Thelia\Model\ConfigQuery;
use Thelia\Model\CountryQuery;
use Thelia\Model\Customer;
use Thelia\Model\CustomerTitle;
use Thelia\Model\CustomerTitleQuery;
use Thelia\Model\Message;
use Thelia\Model\MessageI18nQuery;
use Thelia\Model\Order;
use Thelia\Model\OrderAddress;
use Thelia\Model\OrderProduct;
use Thelia\Test\IntegrationTestCase;
use Twig\Environment;
use Twig\Sandbox\SecurityError;
use TwigEngine\Command\CheckMessagesCommand;
use TwigEngine\Template\Security\InlineTemplatePolicy;

/**
 * The messages the shop and its modules are installed with, in every language, and the records
 * they are sent with, under the policy of the application.
 */
class ShippedMessagesInSandboxTest extends IntegrationTestCase
{
    public function testEveryStoredMessageRendersAsItWouldWithoutTheSandbox(): void
    {
        $parser = $this->parser();
        $twig = $this->getService(Environment::class);
        $twig->disableStrictVariables();
        $compared = 0;

        $variableSets = [
            ['summary' => [['label' => 'Total', 'value' => '10 €']], 'is_empty' => false, 'attachment_name' => 'report.csv', 'recipient' => 'shop', 'status' => 'accepted'],
            ['summary' => [], 'is_empty' => true, 'attachment_name' => null, 'recipient' => 'customer', 'status' => 'rejected'],
        ];

        foreach (MessageI18nQuery::create()->find() as $message) {
            foreach ([$message->getSubject(), $message->getHtmlMessage(), $message->getTextMessage()] as $stored) {
                $source = LegacyMessagePlaceholders::interpolate($stored);

                if ('' === trim($source)) {
                    continue;
                }

                foreach ($variableSets as $variables) {
                    $variables += [
                        'locale' => $message->getLocale(), 'order_ref' => 'ORD1', 'quote_ref' => 'QUO1', 'return_ref' => 'RET1',
                        'subscription_ref' => 'SUB1', 'company_name' => 'Fish & Co', 'report_title' => 'Sales', 'export_title' => 'Orders',
                        'period_start' => '01/12', 'period_end' => '31/12', 'failure_count' => 2,
                        'download_url' => 'https://shop.test/export?a=1&b=2', 'download_expires_at' => '31/12',
                    ];

                    $this->assertSame(
                        $twig->createTemplate($source)->render($variables),
                        $parser->renderString($source, $variables),
                        \sprintf('Message %d in %s', $message->getId(), $message->getLocale())
                    );
                    ++$compared;
                }
            }
        }

        $this->assertGreaterThan(100, $compared);
    }

    public function testAMessageReadsTheCustomerAndTheOrderItIsSentWith(): void
    {
        $order = (new Order())->setRef('ORD1')->setCustomer((new Customer())->setFirstname('Zoé'));
        $order->addOrderProduct((new OrderProduct())->setTitle('Horatio'));

        $this->assertSame('Zoé ORD1 Horatio', $this->parser()->renderString(
            '{{ order.customer.firstname }} {{ order.ref }} {% for product in order.orderProducts %}{{ product.title }}{% endfor %}',
            ['order' => $order]
        ));
    }

    #[DataProvider('accessorsThatLeaveTheMessage')]
    public function testAnAccessorThatLeavesTheMessageIsRefused(string $class, string $method): void
    {
        $this->expectException(SecurityError::class);

        $this->getService(InlineTemplatePolicy::class)->checkMethodAllowed(new $class(), $method);
    }

    /**
     * @return iterable<string, array{class-string, string}>
     */
    public static function accessorsThatLeaveTheMessage(): iterable
    {
        yield 'a credential' => [Customer::class, 'getPassword'];
        yield 'a whole record' => [Customer::class, 'toArray'];
        yield 'a column by its name' => [Customer::class, 'getByName'];
        yield 'the printed record' => [Customer::class, '__toString'];
        yield 'the customers who share a title' => [CustomerTitle::class, 'getCustomers'];
        yield 'a service' => [Order::class, 'getPaymentModuleInstance'];
        yield 'a record that is not shop data' => [Config::class, 'getValue'];
        yield 'a write' => [Order::class, 'setRef'];
    }

    public function testTheRequestTheSessionAndTheEnvironmentAreNotVariablesOfAMessage(): void
    {
        $this->expectException(SecurityError::class);
        $this->expectExceptionMessage('The variable "app" is not available');

        $this->parser()->renderString('{{ app.environment }}', ['app' => (object) ['environment' => 'test']]);
    }

    public function testASettingMarkedAsProtectedIsRefusedAndAPublicOneIsRead(): void
    {
        ConfigQuery::write('message_test_public', 'public', false);
        ConfigQuery::write('message_test_protected', 'protected', true);

        $this->assertSame('public', $this->parser()->renderString('{{ config("message_test_public") }}'));

        $this->expectException(SecurityError::class);

        $this->parser()->renderString('{{ config("message_test_protected") }}');
    }

    public function testTheEnvironmentOfTheProcessIsNotASetting(): void
    {
        $_ENV['MESSAGE_TEST_VARIABLE'] = 'environment';

        try {
            $this->assertSame('none', $this->parser()->renderString('{{ config("message_test_variable", "none") }}'));
        } finally {
            unset($_ENV['MESSAGE_TEST_VARIABLE']);
        }
    }

    public function testAMessageReadsTheShopThroughLoops(): void
    {
        $country = CountryQuery::create()->findOneByIsoalpha2('FR');
        $source = '{% for country in loop("country", "country", {id: id}) %}{{ country.ISOALPHA2 }}{% endfor %} {{ loopCount("country", {id: id}) }}';

        $this->assertSame('FR 1', $this->parser()->renderString($source, ['id' => $country->getId()]));
    }

    public function testAMessageReadsAnAddressOfAnOrder(): void
    {
        $address = (new OrderAddress())
            ->setFirstname('Zoé')->setLastname('Martin')->setAddress1('12 rue des Lilas')->setZipcode('63000')->setCity('Clermont-Ferrand')
            ->setCustomerTitleId(CustomerTitleQuery::create()->findOne()->getId())
            ->setCountryId(CountryQuery::create()->findOneByIsoalpha2('FR')->getId());
        $address->save();

        $this->assertStringContainsString('12 rue des Lilas', $this->parser()->renderString('{{ format_address(id, "fr_FR")|raw }}', ['id' => $address->getId()]));
    }

    public function testTheLoopOfTheSettingsGivesAPublicOneAndRefusesAProtectedOne(): void
    {
        ConfigQuery::write('message_test_public', 'public', false);
        ConfigQuery::write('message_test_protected', 'protected', true);
        $source = '{% for setting in loop("setting", "config", {variable: name, hidden: "*", force_return: true}) %}{{ setting.VALUE }}{% endfor %}';

        $this->assertSame('public', $this->parser()->renderString($source, ['name' => 'message_test_public']));

        $this->expectException(SecurityError::class);

        $this->parser()->renderString($source, ['name' => 'message_test_protected']);
    }

    public function testAPathLeavesTheParametersOfTheCurrentRequestOut(): void
    {
        $request = Request::create('http://localhost/?of_the_request=1');
        $request->setSession(new Session(new MockArraySessionStorage()));
        $requestStack = $this->getService('request_stack');
        $requestStack->push($request);

        try {
            $twig = $this->getService(Environment::class);
            $source = '{{ path("admin", {router: "admin", mine: 2}) }}';

            // The function of the themes adds them when a router is named.
            $this->assertStringContainsString('of_the_request', $twig->createTemplate($source)->render());

            $path = $this->parser()->renderString($source);
            $this->assertStringContainsString('mine=2', $path);
            $this->assertStringNotContainsString('of_the_request', $path);
        } finally {
            $requestStack->pop();
        }
    }

    public function testTheCommandListsTheMessagesThePolicyRefuses(): void
    {
        $tester = new CommandTester($this->getService(CheckMessagesCommand::class));

        $this->assertSame(Command::SUCCESS, $tester->execute([]), $tester->getDisplay());

        (new Message())->setName('message_test')->setLocale('en_US')->setSubject('{{ constant("PHP_VERSION") }}')->setTextMessage('{$order_ref}')->save();

        $this->assertSame(Command::FAILURE, $tester->execute([], ['interactive' => false]));
        $this->assertMatchesRegularExpression('/message_test\s+en_US\s+subject\s+The function "constant" is not allowed/', $tester->getDisplay());
        $this->assertStringContainsString('1 refusals', $tester->getDisplay());
    }

    private function parser(): ParserInterface
    {
        return $this->getService(ParserResolver::class)->getDefaultParser();
    }
}
