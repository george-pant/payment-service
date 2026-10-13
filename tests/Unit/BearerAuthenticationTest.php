<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Application\Contract\TokenVerifier;
use App\Application\Security\AuthenticatedMerchand;
use App\Http\Middleware\BearerAuthentication;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Exception\HttpUnauthorizedException;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;

final class BearerAuthenticationTest extends TestCase
{
    public static function invalidHeaders(): array
    {
        return [
            'missing' => [[]],
            'wrong scheme' => [['Basic test']],
            'empty bearer' => [['Bearer']],
            'multiple tokens' => [['Bearer one, Bearer two']],
            'duplicate headers' => [['Bearer one', 'Bearer two']],
            'oversized' => [['Bearer ' . str_repeat('a', 8193)]],
        ];
    }

    #[DataProvider('invalidHeaders')]
    public function testRejectsMalformedCredentialsBeforeVerification(array $headers): void
    {
        $verifier = $this->createMock(TokenVerifier::class);
        $verifier->expects($this->never())->method('verify');
        $handler = $this->createMock(RequestHandlerInterface::class);
        $handler->expects($this->never())->method('handle');
        $request = (new ServerRequestFactory())->createServerRequest('POST', '/api/v1/payments');
        if ($headers !== []) {
            $request = $request->withHeader('Authorization', $headers);
        }
        $this->expectException(HttpUnauthorizedException::class);
        (new BearerAuthentication($verifier))->process($request, $handler);
    }

    public function testPassesVerifiedAuthenticatedMerchandToHandler(): void
    {
        $authenticatedMerchant = new AuthenticatedMerchand('merchant-test');
        $verifier = $this->createMock(TokenVerifier::class);
        $verifier->expects($this->once())->method('verify')->with('valid-token')->willReturn($authenticatedMerchant);
        $handler = $this->createMock(RequestHandlerInterface::class);
        $response = (new ResponseFactory())->createResponse();
        $handler->expects($this->once())->method('handle')
            ->with($this->callback(static fn (ServerRequestInterface $request): bool => $request->getAttribute(AuthenticatedMerchand::class) === $authenticatedMerchant))
            ->willReturn($response);
        $request = (new ServerRequestFactory())->createServerRequest('POST', '/api/v1/payments')
            ->withHeader('Authorization', 'bearer valid-token');
        $this->assertSame($response, (new BearerAuthentication($verifier))->process($request, $handler));
    }

    public function testRejectsUnknownToken(): void
    {
        $verifier = $this->createStub(TokenVerifier::class);
        $verifier->method('verify')->willReturn(null);
        $handler = $this->createMock(RequestHandlerInterface::class);
        $handler->expects($this->never())->method('handle');
        $request = (new ServerRequestFactory())->createServerRequest('POST', '/api/v1/payments')
            ->withHeader('Authorization', 'Bearer unknown');
        $this->expectException(HttpUnauthorizedException::class);
        (new BearerAuthentication($verifier))->process($request, $handler);
    }

}
