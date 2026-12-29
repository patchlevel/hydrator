# Upcasting

Over time the shape of your stored data drifts away from your classes: fields
get renamed, split or merged. Upcasting reshapes the stored array on the fly
while it is hydrated, so old payloads keep loading into your current classes
without a migration of the underlying storage.

:::tip
If a field was only renamed, you don't need an upcaster. List the former name
as an [alias](hydrator.md#aliases) of the field instead.
:::

## Setup

Register the `UpcastExtension` on the builder and pass it a list of upcasters.
Each upcaster receives the raw data array and returns a reshaped array.

```php
use Patchlevel\Hydrator\Extension\Upcast\CallbackUpcaster;
use Patchlevel\Hydrator\Extension\Upcast\UpcastExtension;
use Patchlevel\Hydrator\StackHydratorBuilder;

$hydrator = (new StackHydratorBuilder())
    ->useExtension(new UpcastExtension(
        beforeMapping: [
            CallbackUpcaster::forClass(
                ProfileCreated::class,
                static function (array $data): array {
                    $data['name'] = $data['firstName'] . ' ' . $data['lastName'];
                    unset($data['firstName'], $data['lastName']);

                    return $data;
                },
            ),
        ],
    ))
    ->build();
```
:::note
Upcasting only runs during [hydration](hydrator.md). Extraction always writes
the current shape, so once an object has been re-extracted its stored payload is
up to date.
:::

## Writing an upcaster

An upcaster implements the `Upcaster` interface. It receives the
[class metadata](hydrator.md), the data array and the context, and returns the
reshaped data. Mark it with the `#[UpcasterFor]` attribute to restrict it to a
single class, so you do not have to check the metadata yourself:

```php
use Patchlevel\Hydrator\Extension\Upcast\Attribute\UpcasterFor;
use Patchlevel\Hydrator\Extension\Upcast\Upcaster;
use Patchlevel\Hydrator\Metadata\ClassMetadata;

#[UpcasterFor(ProfileCreated::class)]
final class RenameEmailUpcaster implements Upcaster
{
    public function upcast(ClassMetadata $metadata, array $data, array $context): array
    {
        $data['email'] = $data['mail'];
        unset($data['mail']);

        return $data;
    }
}
```
:::note
`#[UpcasterFor]` is more than a convenience: the `UpcastMiddleware` reads it to
know it can be [skipped](extensions.md#skipping-middlewares) entirely for
classes it does not target. Without it, the upcaster is called for every
class, so if you do check the metadata yourself, the middleware has no way of
knowing and always calls it.
:::

For the common case of a single class and a closure, use the
`CallbackUpcaster`. It compares the class name for you and only invokes the
callback for a match, and the `UpcastMiddleware` recognizes it the same way it
recognizes `#[UpcasterFor]`. The callback receives the data and the context:

```php
use Patchlevel\Hydrator\Extension\Upcast\CallbackUpcaster;

$upcaster = CallbackUpcaster::forClass(
    ProfileCreated::class,
    static function (array $data, array $context): array {
        $data['email'] = $data['mail'];
        unset($data['mail']);

        return $data;
    },
);
```
## When upcasters run

The hydrator decodes the stored payload in stages: first it is read as raw
values, then [normalizers](normalizer.md) decode each field, and finally the
object is built. The `UpcastExtension` can hook into two of these stages, and
you pass your upcasters to the matching argument.

| Argument | Runs | Works on |
| --- | --- | --- |
| `beforeEncoding` | before the values are decoded | the raw stored values (strings, ints, ...) |
| `beforeMapping` | after decoding, right before the object is built | the decoded values (enums, dates, value objects, ...) |

Use `beforeEncoding` when you rename or restructure fields whose raw form is
enough, and `beforeMapping` when you need the already decoded values.

```php
use Patchlevel\Hydrator\Extension\Upcast\UpcastExtension;

$extension = new UpcastExtension(
    beforeEncoding: [$renameFieldUpcaster],
    beforeMapping: [$mergeNameUpcaster],
);
```
:::warning
The [cryptography](cryptography.md) extension decrypts values during the
decoding stage. A `beforeEncoding` upcaster therefore still sees the encrypted
values, while a `beforeMapping` upcaster sees the decrypted ones. Pick the
stage that matches the data you need.
:::

## Versions

Upcasters usually have to find out the shape of the stored data themselves,
for example by checking which fields exist. If you store a version together
with the data, the upcasters can rely on it instead. Give each upcaster the
version of the data it expects with `from`, it returns the data of the next
version. Pass the version of the stored data per class in the context with
`UpcastExtension::VERSIONS`.

```php
use Patchlevel\Hydrator\Extension\Upcast\CallbackUpcaster;
use Patchlevel\Hydrator\Extension\Upcast\UpcastExtension;
use Patchlevel\Hydrator\StackHydratorBuilder;

$hydrator = (new StackHydratorBuilder())
    ->useExtension(new UpcastExtension(
        beforeMapping: [
            CallbackUpcaster::forClass(
                ProfileCreated::class,
                static function (array $data): array {
                    $data['name'] = $data['firstName'] . ' ' . $data['lastName'];
                    unset($data['firstName'], $data['lastName']);

                    return $data;
                },
                from: 1,
            ),
            CallbackUpcaster::forClass(
                ProfileCreated::class,
                static function (array $data): array {
                    $data['email'] = strtolower($data['email']);

                    return $data;
                },
                from: 2,
            ),
        ],
    ))
    ->build();

$profile = $hydrator->hydrate(
    ProfileCreated::class,
    $payload,
    [UpcastExtension::VERSIONS => [ProfileCreated::class => $version]],
);
```
Data of version 1 runs through both upcasters, data of version 2 only through
the second one and data of version 3, the current one, through none of them.
Upcasters without a version run for data of every version, as before. An
upcaster class gets its version with the attribute,
`#[UpcasterFor(ProfileCreated::class, from: 1)]`.

:::note
Without a version in the context the data is treated as up to date, the
versioned upcasters don't run. The version only applies to the given class, the
data of nested objects is part of its shape.
:::

:::warning
Register the versioned upcasters of a class in the order of their versions,
the `UpcastMiddleware` throws an `UpcastersNotInVersionOrder` exception
otherwise.
:::

## Learn more

* [How to write your own extension](extensions.md)
* [How to decode values with normalizers](normalizer.md)
* [How to encrypt sensitive data](cryptography.md)
