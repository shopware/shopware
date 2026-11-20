# 6.6.10.34 (upcoming)

## Security Fixes

### Twig templates can no longer render arbitrary controllers

Twig `controller()` now accepts only controllers that are explicitly allowed for a template sub-request.
A template can no longer use `render(controller(...))` to call a PHP function, a service method, or a controller action and thereby skip that action's route checks.
`render()`, `render_*()`, and `fragment_uri()` check every controller reference again, also one passed as the `alt` option.
A fragment URL passed to `render()` or `render_esi()`, directly or as the `alt` option, is rejected with `FRAMEWORK__TWIG_FRAGMENT_URI_NOT_ALLOWED`.

Embed a real route with `render_esi(path('route_name'))` or `render(url('route_name'))` instead.
The profiler query explain action and the Symfony Web Profiler panels remain available in development.
A plugin that still needs an unrouted template call tags that controller service with `shopware.twig.allowed_controller` and sets the `controller` attribute to `ClassName::method`:

```xml
<service id="MyPlugin\Controller\MyFragmentController">
    <tag name="controller.service_arguments"/>
    <tag name="shopware.twig.allowed_controller" controller="MyPlugin\Controller\MyFragmentController::renderAction"/>
</service>
```

That call does not pass through the route's access checks, and the template cannot supply the context, sales channel, OAuth, or maintenance attributes of that request, so only tag an action that is safe to render from any template.
A rejected reference fails template rendering with `FRAMEWORK__TWIG_CONTROLLER_NOT_ALLOWED`.

# 6.6.10.32 (upcoming)

## Security Fixes

### API association compatibility

Admin API and Store API requests, and app scripts using `services.repository` or `services.store`, ignore requested associations that are not visible in the caller's API scope, including their nested criteria.
Selections in `fields` that traverse a non-visible association are also ignored.
Valid selections and associations or fields added by server code are preserved.
If no field selections remain, the normal read behavior applies, with API response visibility still enforced.
These selections are ignored silently, including in debug mode.
Starting with 6.8, these requests fail with HTTP 400 and `FRAMEWORK__ACCESSOR_NOT_ALLOWED`; remove non-visible associations and field selections that traverse them before upgrading.
Filters, sorting and aggregations retain their existing validation.
App permissions do not grant additional association visibility through `services.store`.
