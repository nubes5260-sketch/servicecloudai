<!DOCTYPE html>
<html lang="es">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>API REST · ServiceCloud AI</title>
  <link rel="icon" href="{{ asset('favicon.ico') }}">
  {{-- Swagger UI (versión fija) sobre el contrato OpenAPI de public/api-docs/openapi.yaml --}}
  <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/swagger-ui-dist@5.17.14/swagger-ui.css">
  <style>
    body { margin: 0; font-family: system-ui, -apple-system, "Segoe UI", sans-serif; background: #fafafa; }
    .barra { display: flex; flex-wrap: wrap; gap: 12px 24px; align-items: center; padding: 14px 24px; background: #0b1220; color: #e5e7eb; }
    .barra strong { font-size: 16px; color: #fff; }
    .barra a { color: #93c5fd; text-decoration: none; font-size: 14px; }
    .barra a:hover { text-decoration: underline; }
    .swagger-ui .topbar { display: none; }
  </style>
</head>
<body>
  <div class="barra">
    <strong>ServiceCloud AI · API REST v1</strong>
    <a href="{{ asset('api-docs/openapi.yaml') }}" download>Contrato OpenAPI (YAML)</a>
    <a href="{{ asset('api-docs/ServiceCloudAI.postman_collection.json') }}" download>Colección de Postman</a>
    <a href="{{ url('/api/ia/docs') }}">Swagger generado por la API de IA</a>
  </div>
  <div id="swagger-ui"></div>
  <script src="https://cdn.jsdelivr.net/npm/swagger-ui-dist@5.17.14/swagger-ui-bundle.js" crossorigin></script>
  <script>
    window.addEventListener('load', () => {
      window.ui = SwaggerUIBundle({
        url: @json(asset('api-docs/openapi.yaml')),
        dom_id: '#swagger-ui',
        deepLinking: true,
        docExpansion: 'none',
        persistAuthorization: true,
        tryItOutEnabled: false,
      });
    });
  </script>
</body>
</html>
