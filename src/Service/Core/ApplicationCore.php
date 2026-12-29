<?php

declare(strict_types=1);

namespace SmolCms\Service\Core;


use SmolCms\Data\Constant\ContextKey;
use SmolCms\Data\Constant\HttpHeader;
use SmolCms\Data\Constant\HttpMethod;
use SmolCms\Data\Constant\HttpStatus;
use SmolCms\Data\Request\Request;
use SmolCms\Data\Response\Response;
use SmolCms\Service\Core\Action\PreControllerActionFacade;
use SmolCms\Service\Factory\RequestFactory;
use SmolCms\Service\Url\PathParamMappingService;
use Throwable;

readonly class ApplicationCore
{
    public function __construct(
        private ServiceBuilder            $serviceBuilder,
        private ApplicationStartupHandler $startupHandler,
        private Router                    $router,
        private HandlerMetadata           $handlerMetadata,
        private RequestFactory            $requestFactory,
        private PathParamMappingService   $pathParamMappingService,
        private PreControllerActionFacade $preControllerActionFacade,
        private ExceptionResponseService  $exceptionResponseService,
        private CliCommandHandler         $cliCommandHandler,
        private CorsService               $corsService,
        private ContextService            $contextService,
    )
    {
    }

    /**
     * Validates route handlers, warms the service graph, and runs startup
     * actions. Returns null on success, or the already-logged framework error
     * response when any startup step fails.
     */
    public function init(): ?Response
    {
        try {
            // Startup failures are logged through the same request correlation
            // as ordinary request handling. CLI runs keep request_id=-.
            if (!$this->contextService->isCliMode()) {
                $this->ensureRequestId();
            }
            // Validate the controller handlers before building the graph: a route
            // pointing at a removed or misspelled method must fail here, not fall
            // back to public metadata at request time.
            $this->validateRouteHandlers();
            // Resolve the configured graph and every route controller once, then
            // freeze the registry. Startup actions and request handling therefore
            // only look up already-built instances.
            $this->serviceBuilder->warmUp($this->router->getControllerIdentifiers());
            $this->startupHandler->runActions();
            return null;
        } catch (Throwable $e) {
            return $this->exceptionResponseService->createResponseFromException($e);
        }
    }

    /**
     * Emits a startup failure response for web requests and reports the CLI
     * failure status without running a command or the CGI pipeline.
     */
    public function completeStartupFailure(Response $response): int
    {
        if ($this->contextService->isCliMode()) {
            return 1;
        }
        $this->output($response);
        return 0;
    }

    private function validateRouteHandlers(): void
    {
        foreach ($this->router->getRoutes() as $routeName => $route) {
            $this->handlerMetadata->validateRoute(
                $routeName,
                $route->controller,
                $route->getHandlerOrDefault(),
            );
        }
    }

    /**
     * Runs a CLI command when the process is in CLI mode.
     *
     * Returns the process exit code for a handled command, or null when the
     * request must continue to CGI handling. The entrypoint owns process
     * termination so command handling can be exercised in-process.
     *
     * Command handlers report executor failures to the operator and rethrow.
     * Translate that failure into a non-zero status without terminating the
     * process here.
     */
    public function runCli(): ?int
    {
        try {
            if (!$this->cliCommandHandler->runCommand()) {
                return null;
            }
        } catch (Throwable) {
            return 1;
        }

        return 0;
    }

    public function runCgi(): void
    {
        $this->ensureRequestId();
        try {
            $request = $this->requestFactory->buildRequestFromGlobals();
        } catch (Throwable $e) {
            $this->output($this->exceptionResponseService->createResponseFromException($e));
            return;
        }
        $response = $this->handleRequest($request);
        $this->output($response);
    }

    /**
     * Test seam used by FunctionalTestCase; production requests enter through
     * runCgi() and are dispatched by handleRequest().
     */
    public function simulateRequest(Request $request): Response
    {
        return $this->handleRequest($request);
    }

    private function handleRequest(Request $request): Response
    {
        // Startup code may already have logged under the same request; reuse
        // that ID so startup and handling share one correlation value.
        $this->ensureRequestId();
        $route = $this->router->getRouteByUrlAndMethod($request->url, $request->method);
        if (!$route) {
            $response = $this->generateMissingRouteResponse($request);
            $this->exceptionResponseService->logResponse($response, $request);
            return $response;
        }
        $controller = $this->serviceBuilder->getService($route->controller);
        $handlerArguments = $this->pathParamMappingService->getPathParamsByUrlPathAndRoutePattern(
            urlPath: $request->url->path,
            routePattern: $route->path
        );
        $handler = $route->getHandlerOrDefault();
        $exceptionLogged = false;
        try {
            $response = $this->preControllerActionFacade->process($request, $controller, $handler, $handlerArguments);
        } catch (Throwable $e) {
            $response = $this->exceptionResponseService->createResponseFromException($e);
            $exceptionLogged = true;
        }
        if (!$response) {
            $response = $this->generateDefaultResponse();
        }
        if (!$exceptionLogged) {
            $this->exceptionResponseService->logResponse($response, $request);
        }
        if ($this->corsService->isCorsEnabled($controller, $handler)) {
            $this->corsService->addResponseHeaders($request, $response);
        }
        return $response;
    }

    private function generateMissingRouteResponse(Request $request): Response
    {
        $allowedMethods = $this->router->getAllowedMethods($request->url);
        if ($allowedMethods === []) {
            return $this->generateDefaultResponse();
        }

        $response = new Response(HttpStatus::METHOD_NOT_ALLOWED);
        $response->addHeader(
            HttpHeader::ALLOW->value,
            $allowedMethods
                |> array_map(static fn(HttpMethod $method): string => $method->value, ?)
                |> implode(', ', ?),
        );
        return $response;
    }

    private function generateDefaultResponse(): Response
    {
        return new Response(HttpStatus::NOT_FOUND);
    }

    /**
     * Generates the request ID at most once. runCgi() calls this before request
     * construction so startup failures are logged with the same ID as handling.
     */
    private function ensureRequestId(): void
    {
        if ($this->contextService->getContext(ContextKey::REQUEST_ID) === null) {
            16
                |> random_bytes(...)
                |> bin2hex(...)
                |> (fn($reqId) => $this->contextService->setContext(ContextKey::REQUEST_ID, $reqId));
        }
    }

    private function output(Response $response): void
    {
        if (!headers_sent()) {
            foreach ($response->getHeaders() as $name => $value) {
                header("$name: $value");
            }
        }
        http_response_code($response->getStatus()->value);
        echo $response->getContent();
    }
}
