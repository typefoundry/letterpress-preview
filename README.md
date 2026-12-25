# Letterpress: the Preview

The page of the preview (`/_email`) and the command `letterpress:export`, for any framework. You do not install it
yourself, the development packages bring it:

- Symfony: `typefoundry/letterpress-dev-bundle`
- Laravel: `typefoundry/letterpress-laravel-dev`

For another framework, implement `PreviewEngine` (the emails, how one is built) and give `EmailPreviewController` its
routes, with the names `ROUTE_*`.

The template engines of `assets`: [LICENSES.md](assets/LICENSES.md).
