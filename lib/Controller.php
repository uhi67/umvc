<?php
/** @noinspection PhpIllegalPsrClassPathInspection */

namespace educalliance\umvc;

use Exception;
use ReflectionException;
use ReflectionMethod;

/**
 * Represents a function in the application.
 * The App dispatcher will run the proper action of the selected Controller class.
 *
 * All main function's paths in the application must be mapped to a Controller class named `<function>Controller`.
 * The `action<Action>` methods are mapped to the function action, e.g. CRUD action names.
 *
 * **Example:**
 * - Suppose the HTTP request is /user/create
 * - The dispatcher finds the UserController class, creates an instance of it, and invokes its go() method
 * - The UserController finds the actionCreate() method, based on the remainder of the path (`/create`)
 * - The actionCreate() method performs the desired function
 *
 * ### Most important properties and methods:
 * - app: the application instance that invoked this controller
 * - path: the path portion passed to the controller (controller name already shifted out)
 * - query: the query part of the original request, as an associative array
 * - beforeAction(): Invoked before each action. if you define it, it must return true to enable the current action.
 * - csvResponse(): generates a CSV-format response from the give dataset
 * - jsonResponse(): generates a JSON-format response from the give dataset
 * - jsonErrorResponse(): generates a JSON-formatted error response (HTTP status is still 200 in this case)
 * - render(): same as ->app->render();
 *
 * @package UMVC Simple Application Framework
 * @property-read string $actionPath -- controller/action, e.g. 'course/update' {@see Controller::getActionPath()}
 */
class Controller extends BaseController
{
    /** @var Asset[] $assets -- registered assets indexed by name */
    public array $assets = [];
    /** @var string|null $classPath -- the controller id path for controller Id property */
    public ?string $classPath = null;
    /**
     * @var bool $enableCsrfValidation -- set false to disable the CSRF check in this controller (e.g. for external callbacks).
     * Effective only if {@see App::$csrfValidation} is enabled.
     */
    public bool $enableCsrfValidation = true;

    public function init(): void
    {
        if (!$this->classPath) {
            $this->classPath = static::getClasspath();
        }
        $this->registerAssets();
    }

    public static function getClassPath(): ?string
    {
        return AppHelper::underscore(preg_replace('/Controller$/', '', static::shortName()), '-');
    }

    /**
     * The full qualified identifier of the action (`"path"/"controller"/"action"`, eg. 'admin/teacher/create')
     * to use as a permission name in access control
     *
     * @return string
     */
    public function getActionPath(): string
    {
        return $this->classPath . '/' . $this->action;
    }

    /**
     * Descendant classes must override and register asset packages here.
     * The default implementation is empty.
     * @return void
     */
    public function registerAssets()
    {
        // This function is intentionally empty. Descendants need not call it.
    }

    // TODO: compare with BaseController!

    /**
     * Determines and performs the requested action using $this controller
     *
     * @return int|string -- output string or exit status
     * @throws ReflectionException
     * @throws Exception
     */
    public function go(): int|string
    {
        // Search for the action method to call
        $methodName = null;
        $this->action = null;
        $func = 'action' . AppHelper::camelize($this->path[0] ?? 'default');
        if (isset($this->path[0]) && is_callable([$this, $func])) {
            $this->action = array_shift($this->path);
            $methodName = $func;
        } else {
            if (is_callable([$this, $func = 'actionDefault'])) {
                $this->action = 'default';
                $methodName = $func;
            }
        }

        // Call the action method with the required parameters from the request
        if ($methodName) {
            if ($this->app->csrfValidation && $this->enableCsrfValidation
                && !App::isSafeRequestMethod() && !$this->app->validateCsrfToken()) {
                throw new Exception('Invalid or missing CSRF token', HTTP::HTTP_BAD_REQUEST);
            }
            if (!$this->beforeAction()) {
                return HTTP::HTTP_FORBIDDEN;
            } // Silently failed
            $args = [];
            $ref = new ReflectionMethod($this, $methodName);
            foreach ($ref->getParameters() as $param) {
                $urlizedParameterName = AppHelper::underscore(AppHelper::camelize($param->name));
                $defaultValue = $param->isOptional() ? $param->getDefaultValue() : null;
                // If the next item of the path is an integer, it can be used as value of $id parameter (get parameter overrides it)
                if ($param->name == 'id' && isset($this->path[0]) && ctype_digit($this->path[0])) {
                    $defaultValue = (int)array_shift($this->path);
                }
                $args[$param->name] = $this->query[$urlizedParameterName] ?? $defaultValue;
                if (!$param->isOptional() && !isset($this->query[$urlizedParameterName]) && $defaultValue === null) {
                    throw new Exception(
                        "The action `$this->action` requires parameter `$urlizedParameterName`",
                        HTTP::HTTP_BAD_REQUEST
                    );
                }
            }
            $status = call_user_func_array([$this, $methodName], $args);
            return $status ?: $this->app->responseStatus;
        }

        // We are here if no action method was found for the request
        $pathInfo = implode('/', $this->path);
        throw new Exception('Unknown action at ' . $pathInfo, HTTP::HTTP_NOT_FOUND);
    }

    /**
     * beforeAction is executed before each action, and cancels the action if returns false.
     * The default behavior is true (enable the action).
     * Called only if the action method exists.
     */
    public function beforeAction(): bool
    {
        return true;
    }

    /**
     * The default action will run if no other match is found on the path elements.
     * The default behavior throws an Exception.
     * Override in your controller, if a default action is needed.
     * @throws Exception
     */
    public function actionDefault()
    {
        throw new Exception('No default action is defined in ' . call_user_func([get_called_class(), 'shortName']));
    }

    /**
     * Outputs a JSON response
     *
     * @param array|object $data -- array or object containing the output data. Null is not permitted, use empty array for empty data
     * @param array $headers -- more custom headers to send
     * @return string
     * @throws Exception -- if the response is not a valid data to convert to JSON.
     */
    public function jsonResponse(object|array $data, array $headers = []): string
    {
        foreach ($headers as $header) {
            $this->app->sendHeader($header);
        }
        $this->app->sendHeader('Content-Type: application/json');
        $result = json_encode($data);
        if (!$result) {
            throw new Exception('Invalid data');
        }
        return $result;
    }

    /**
     * Outputs a CSV response.
     * The data must be a 2-dim array containing plain text.
     * If a header line is needed, it must be in the data.
     *
     * @param array[] $models -- array containing the output data. Null is not permitted, use empty array for empty data
     * @param array $headers -- more custom headers to send
     * @return int -- exit status
     * @throws Exception -- if the response is not a valid data to convert to JSON.
     */
    public function csvResponse(array $models, array $headers = []): int
    {
        foreach ($headers as $header) {
            $this->app->sendHeader($header);
        }
        $contentType = ENV == 'local' ? 'text/plain; charset=UTF-8' : 'application/csv; charset=UTF-8';
        $this->app->sendHeader("Content-Type: $contentType");
        $this->app->sendHeader("Cache-Control: no-cache, must-revalidate");  // HTTP/1.1

        if (empty($models)) {
            echo "No results.", PHP_EOL;
        } else {
            $s = fopen('php://output', 'w');
            fputs($s, chr(239) . chr(187) . chr(191)); // UTF8_BOM, unless Excel doesn't recognize UTF8 characters
            foreach ($models as $model) {
                fputcsv($s, array_values($model), ';');
            }
            fclose($s);
        }
        return App::EXIT_STATUS_OK;
    }

    /**
     * Returns an error response
     *
     * @param string|mixed $message -- The error message (can be another structure)
     * @param int $status
     * @return string
     * @throws Exception
     */
    public function jsonErrorResponse(mixed $message, int $status = HTTP::HTTP_INTERNAL_SERVER_ERROR, ?array $info = null): string
    {
        $protocol = ($_SERVER['SERVER_PROTOCOL'] ?? 'HTTP/1.0');
        $title = HTTP::$statusTexts[$status] ?? '';
        $this->app->sendHeader($protocol . ' ' . $status . ' ' . $title);
        $response = [
            'status' => $status,
            'error' => $message,
        ];
        if($info) $response['info'] = $info;
        return $this->jsonResponse($response);
    }

    /**
     * Returns an error response
     *
     * @param string $error -- The error message
     * @param string $format -- HTML: displays a HTML error page; JSON: returns a JSON error response
     * @param int $status
     * @return string -- the JSON response
     * @throws Exception -- in the case of HTML (Exception will be caught and displayed as HTML)
     */
    public function errorResponse(
        string $error,
        string $format = 'HTML',
        int $status = HTTP::HTTP_INTERNAL_SERVER_ERROR
    ): string {
        if ($format == 'JSON') {
            return $this->jsonErrorResponse($error, $status);
        }
        throw new Exception($error);
    }

    /**
     * ## A shortcut for app->render with optional localized view selection.
     *
     * **Definitions of localized views:**
     * - default view: the original view path without localization, e.g 'main/index'
     * - localized view: the view path with locale code, e.g. 'main/en/index' or 'main/en-GB/index' whichever fits better.
     * - locale can be an ISO 639-1 language code ('en') optionally extended with a ISO 3166-1-a2 region ('en-GB')
     *
     * **Rules for locale and language codes**
     * - If current locale is 'en-GB', the path with 'en-GB' is preferred, otherwise 'en' is used.
     * - If current locale is 'en', the path with 'en' is used, no any 'en-*' is recognized.
     * - If current locale is 'en-US', the path with 'en-US' is preferred, but no other 'en-*' is used.
     *
     * **Locale selection:**
     * - true/null: use current locale if the localized view exists, otherwise use the default view
     * - false: do not use localized view, even if exists. If the default view does not exist, an exception occurs.
     * - explicit locale: use the specified locale, as defined at 'true' case.
     *
     * @param string $viewName -- basename of a php view-file in the `views` directory, without extension and without localization code
     * @param array $params -- parameters to assign to variables used in the view
     * @param string|null $layout -- the layout applied to this render after the view rendered. If false, no layout will be applied.
     * @param array $layoutParams -- optional parameters for the layout view
     * @param bool|string|null $locale -- use localized layout selection (ISO 639-1 language / ISO 3166-1-a2 locale), see above
     *
     * @return int|string
     * @throws Exception
     */
    public function render(
        string $viewName,
        array $params = [],
        ?string $layout = null,
        array $layoutParams = [],
        bool|string|null $locale = null
    ): int|string {
        if ($locale === null || $locale === true) {
            $locale = $this->app->locale;
        }
        if ($locale) {
            // Priority order: 1. Localized view (with long or short locale) / 2. untranslated / 3. default-locale view (long/short)
            $lv = $this->localizedView($viewName, $locale);
            if (!$lv && !($this->app->viewFile($viewName) && file_exists($this->app->viewFile($viewName)))) {
                $lv = $this->localizedView($viewName, App::$app->source_locale);
            }
            if ($lv) {
                $viewName = $lv;
            }
        }
        return $this->app->render($viewName, $params, $layout, $layoutParams);
    }

    /**
     * Returns a localized view name using long or short locale. Checks if the view file exists.
     * Returns null if none of them exists.
     *
     * @param string $viewName
     * @param string $locale
     * @return string|null
     * @throws Exception
     */
    private function localizedView(string $viewName, string $locale): ?string
    {
        // Look up a view file using full locale
        $lv = $this->localizedViewName($viewName, $locale);
        if ($this->app->viewFile($lv) && file_exists($this->app->viewFile($lv))) {
            return $lv;
        }
        // Look up a view file using short language code
        $lv = $this->localizedViewName($viewName, substr($locale, 0, 2));
        if ($this->app->viewFile($lv) && file_exists($this->app->viewFile($lv))) {
            return $lv;
        }
        return null;
    }

    private function localizedViewName(string $viewName, string $locale): string
    {
        $p = strrpos($viewName, '/');
        if ($p === false) {
            $p = -1;
        }
        return substr($viewName, 0, $p + 1) . $locale . '/' . substr($viewName, $p + 1);
    }

    /**
     * @param Asset $asset
     * @return void
     */
    public function registerAsset(Asset $asset): void
    {
        $this->assets[$asset->name] = $asset;
    }

    /**
     * Link registered assets (optionally filtered by extensions)
     *
     * @param string|string[]|null $extensions -- extension name(s), e.g. 'css', default is null == all extensions
     * @return string -- the generated HTML code
     * @throws Exception
     */
    public function linkAssets(array|string|null $extensions = null): string
    {
        $html = '';
        foreach ($this->assets as $asset) {
            foreach ($asset->files as $file) {
                // Iterate a file pattern in the cache (use extension filter)
                Asset::matchPattern($asset->dir, '', $file, function ($file) use ($asset, $extensions, &$html) {
                    $ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));
                    if (!$extensions || in_array($ext, (array)$extensions)) {
                        $html .= match ($ext) {
                            'css' => Html::link([
                                'rel' => 'stylesheet',
                                'href' => $asset->url($file)
                            ]),
                            'js' => Html::tag('script', '', [
                                'src' => $asset->url($file)
                            ]),
                            default => throw new Exception("Unknown asset extension `$ext`"),
                        };
                    }
                });
            }
        }
        return $html;
    }
}
