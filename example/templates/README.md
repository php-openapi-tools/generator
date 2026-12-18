# {{ package.name }}

Non-Blocking first {{ package.metadata.name }} client. This repository is a sub split of [`github-root`](https://github.com/php-api-clients/github-root), so send changes there.

{{ package.metadata.description }}

## Supported operations

{% for path in representation.client.paths %}
{% for operation in path.operations %}

### {{ operation.operationId }}

{{ operation.summary }}

Using the `call` method:

```php
$client->call('{{ operation.matchMethod }} {{ operation.path }}'{% if operation.parameters|length > 0 %}, [
{% for parameter in operation.parameters %}        '{{ parameter.targetName }}' => {% if parameter.type == 'string' %}'{% endif %}{{ parameter.example.raw }}{% if parameter.type == 'string' %}'{% endif %},
{% endfor %}]{% endif %});
```

Operations method:

```php
$client->operations()->{{ operation.groupCamel }}()->{{ operation.nameCamel }}(
{% if operation.parameters|length > 0 %}{% for parameter in operation.parameters %}        {{ parameter.targetName }}: {% if parameter.type == 'string' %}'{% endif %}{{ parameter.example.raw }}{% if parameter.type == 'string' %}'{% endif %},
{% endfor %}{% endif %});
```

{% if operation.externalDocs != null %}
You can find more about this operation over at the [{{ operation.externalDocs.description }}]({{ operation.externalDocs.url }}).
{% endif %}

{% endfor %}
{% endfor %}
