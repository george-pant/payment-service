<?php

declare(strict_types=1);

use App\Application\Contract\MerchantNotifier;
use App\Application\Contract\PaymentGatewayResolverInterface;
use App\Application\Contract\TokenVerifier;
use App\Application\Payment\PaymentGatewayResolver;
use App\Domain\Merchant\MerchantRepositoryInterface;
use App\Domain\Payment\PaymentRepositoryInterface;
use App\Infrastructure\Auth\MerchantApiKeyVerifier;
use App\Infrastructure\Email\EmailTemplateRenderer;
use App\Infrastructure\Email\SmtpEmailSender;
use App\Infrastructure\Email\SmtpMerchantNotifier;
use App\Infrastructure\Logging\ErrorLogLogger;
use App\Infrastructure\PaymentGateway\AuthorizeNetGateway;
use App\Infrastructure\PaymentGateway\StripeGateway;
use App\Infrastructure\Persistence\PdoMerchantRepository;
use App\Infrastructure\Persistence\PdoPaymentRepository;

use function DI\autowire;
use function DI\env;
use function DI\factory;
use function DI\get;

use League\OpenAPIValidation\PSR15\ValidationMiddleware;
use League\OpenAPIValidation\PSR15\ValidationMiddlewareBuilder;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Log\LoggerInterface;
use Slim\Middleware\BodyParsingMiddleware;
use Slim\Psr7\Factory\ResponseFactory;
use Stripe\StripeClient;

return [
    MerchantNotifier::class => autowire(SmtpMerchantNotifier::class),
    EmailTemplateRenderer::class => autowire(EmailTemplateRenderer::class)
        ->constructorParameter('directory', __DIR__ . '/../templates/emails'),
    ValidationMiddleware::class => static fn (): ValidationMiddleware =>
        (new ValidationMiddlewareBuilder())->fromYamlFile(__DIR__ . '/openapi.yaml')->getValidationMiddleware(),
    BodyParsingMiddleware::class => autowire(BodyParsingMiddleware::class),
    ResponseFactoryInterface::class => autowire(ResponseFactory::class),
    LoggerInterface::class => autowire(ErrorLogLogger::class),
    TokenVerifier::class => autowire(MerchantApiKeyVerifier::class),
    PDO::class => factory(static function (
        string $host,
        string $port,
        string $name,
        string $user,
        string $password,
        string $ssl,
    ): PDO {
        foreach ([$host, $name, $user, $password] as $value) {
            if ($value === '') {
                throw new RuntimeException('Database configuration values must not be empty.');
            }
        }
        foreach ([$host, $name] as $value) {
            if (preg_match('/[;\s\x00\x27\x22\\\\]/', $value)) {
                throw new RuntimeException('Invalid database connection configuration.');
            }
        }
        if (!ctype_digit($port) || (int) $port < 1 || (int) $port > 65535
            || !in_array($ssl, ['disable', 'allow', 'prefer', 'require', 'verify-ca', 'verify-full'], true)) {
            throw new RuntimeException('Invalid database connection configuration.');
        }
        return new PDO("pgsql:host={$host};port={$port};dbname={$name};sslmode={$ssl};connect_timeout=5", $user, $password, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
    })
        ->parameter('host', env('DB_HOST'))
        ->parameter('port', env('DB_PORT'))
        ->parameter('name', env('DB_NAME'))
        ->parameter('user', env('DB_USER'))
        ->parameter('password', env('DB_PASSWORD'))
        ->parameter('ssl', env('DB_SSLMODE', 'prefer')),
    MerchantRepositoryInterface::class => autowire(PdoMerchantRepository::class),
    PaymentRepositoryInterface::class => autowire(PdoPaymentRepository::class),
    StripeClient::class => static fn (): StripeClient => new StripeClient(['max_network_retries' => 0]),
    'stripe.api_key' => env('STRIPE_SECRET_KEY', ''),
    'authorize.api_login_id' => env('AUTHORIZENET_API_LOGIN_ID', ''),
    'authorize.transaction_key' => env('AUTHORIZENET_TRANSACTION_KEY', ''),
    StripeGateway::class => autowire(StripeGateway::class)
        ->constructorParameter('apiKey', get('stripe.api_key')),
    AuthorizeNetGateway::class => autowire(AuthorizeNetGateway::class)
        ->constructorParameter('apiLoginId', get('authorize.api_login_id'))
        ->constructorParameter('transactionKey', get('authorize.transaction_key')),
    PaymentGatewayResolverInterface::class => autowire(PaymentGatewayResolver::class)
        ->constructorParameter('gateways', [
            'stripe' => get(StripeGateway::class),
            'authorize_net' => get(AuthorizeNetGateway::class),
        ]),
    'smtp.dsn' => env('SMTP_DSN', ''),
    'smtp.from' => env('MAIL_FROM', ''),
    SmtpEmailSender::class => autowire(SmtpEmailSender::class)
        ->constructorParameter('dsn', get('smtp.dsn'))
        ->constructorParameter('from', get('smtp.from')),
];
