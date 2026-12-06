<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Unit\Privacy;

use ApiPlatform\Metadata\Post;
use Calendify\Core\Api\IdentityAccess\AccountErasureInterface;
use Calendify\Core\Api\IdentityAccess\Dto\AccountErasureResult;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\IdentityAccess\Value\Network\ClientAddress;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Accounts\Http\Security\ApiPrincipal;
use Calendify\Core\Module\Privacy\Http\Resource\ErasureConfirmationInput;
use Calendify\Core\Module\Privacy\Http\State\ErasureConfirmationProcessor;
use Calendify\Core\Shared\Http\ApiContext;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\Routing\Generator\UrlGenerator;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\RouteCollection;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

final class ErasureConfirmationProcessorTest extends TestCase
{
    /** @return iterable<string,array{bool,bool}> */
    public static function outcomes(): iterable
    {
        yield 'complete' => [false, true];
        yield 'file cleanup pending' => [true, true];
        yield 'external log failure after commit' => [false, false];
    }

    #[DataProvider('outcomes')]
    public function testCommittedResultReportsExternalEffectsWithoutAContinuationCapability(
        bool $pending,
        bool $recorded,
    ): void {
        $actor = new AuthenticatedAccount(Identity::create(), '1');
        [$context, $request] = $this->context($actor);
        $api = $this->createMock(AccountErasureInterface::class);
        $api
            ->expects(self::once())->method('confirm')->with(
                $actor,
                'invented password',
                self::isInstanceOf(ClientAddress::class),
            )
            ->willReturn(new AccountErasureResult($pending, $recorded));
        $result = (new ErasureConfirmationProcessor($context, $api))->process(
            new ErasureConfirmationInput('invented password', true),
            new Post(),
        );
        self::assertSame(['cleanupPending' => $pending, 'logRecorded' => $recorded], get_object_vars($result));
        self::assertFalse($request->attributes->has('_calendify_erasure_pending'));
    }

    /** @return array{ApiContext,Request} */
    private function context(?AuthenticatedAccount $actor = null): array
    {
        $request = Request::create('/api/v1/account/erasure', 'POST', server: ['REMOTE_ADDR' => '192.0.2.31']);
        $requests = new RequestStack();
        $requests->push($request);
        $tokens = new TokenStorage();
        if (null !== $actor) {
            $tokens->setToken(new UsernamePasswordToken(new ApiPrincipal($actor), 'api', ['ROLE_CORE_CLIENT']));
        }

        return [
            new ApiContext(
                requests: $requests, tokens: $tokens, enabled: true, urls: new UrlGenerator(
                    new RouteCollection(), new RequestContext(),
                ),
            ),
            $request,
        ];
    }

    public function testConfirmationRequiresCurrentBearerAuthority(): void
    {
        [$context] = $this->context();
        $api = $this->createMock(AccountErasureInterface::class);
        $api->expects(self::never())->method('confirm');
        try {
            (new ErasureConfirmationProcessor($context, $api))->process(
                new ErasureConfirmationInput('invented password', true),
                new Post(),
            );
            self::fail('Current bearer authority is required before confirmation.');
        } catch (HttpException $failure) {
            self::assertSame(401, $failure->getStatusCode());
        }
    }

    public function testMissingAccountConfirmationCannotReachCore(): void
    {
        [$context] = $this->context(new AuthenticatedAccount(Identity::create(), '1'));
        $api = $this->createMock(AccountErasureInterface::class);
        $api->expects(self::never())->method('confirm');
        $this->expectExceptionMessage('request.invalid');
        (new ErasureConfirmationProcessor($context, $api))->process(
            new ErasureConfirmationInput('invented password', false),
            new Post(),
        );
    }
}
