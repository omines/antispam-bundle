# Advanced Usage

## Examples

### Testing your application

Antispam measures are all fine and great, until you start to write functional tests for your application and you
discover after hours of debugging that all your form submissions are failing because your tests are actually behaving
exactly like spambots on your own application, and being stopped by this bundle.

It is recommended to disable the entire bundle when testing in the config:
```yaml title="config/packages/antispam.yaml" linenums="1" hl_lines="3"
when@test:
    antispam:
        enabled: false
```
But what if we actually *want* to test the anti-spam measures? Just enable it again for the test you are running:
```php linenums="1"
use Omines\AntiSpamBundle\AntiSpam;

$antispam = static::getContainer()->get(AntiSpam::class);
$antispam->enable();
```

### "Fake pass"

A spammer who sees success is a happy spammer. One of the problems we have to cope with these days is that some people
actually consider it an effective strategy to pay people to randomly fill in forms on the internet. If actual people see
their spam is rejected, they might actually want to try again. Let's discourage that.

To lure the spammer into believing their spam was accepted and is going to be read, we have to enable `passive` mode on
the form profile:

```yaml linenums="1" hl_lines="4"
antispam:
  profiles:
    my_form:
      passive: true

      # Rest of your configuration
```
Our form will now pass, regardless of the violations. We can however use the result of the last test, which is always
stored in the `AntiSpam` class!
```php linenums="1" hl_lines="9 10 11 12 13"
#[Route('/contact')]
public function fakeSuccess(Request $request): Response
{
    $form = $this->createForm(ContactForm::class, options: [
        'antispam_profile' => 'my_form',
    ]);
    $form->handleRequest($request);
    if ($form->isSubmitted() && $form->isValid()) {
        if (!AntiSpam::isSpam()) {
            // Only send an actual email if the form did not trigger
            // spam detections!
            $this->sendEmailTo('site-owner@example.org', $form->getData());
        }
        $this->addFlash('message', 'Form passed');
    }

    return $this->render('form.html.twig', [
        'form' => $form->createView(),
    ]);
}
```

## The `AntiSpam` service

The `Omines\AntiSpamBundle\AntiSpam` service is the entry point to the bundle at runtime, and can be injected anywhere through autowiring.

| Method                          | Description                                                                                                            |
|---------------------------------|------------------------------------------------------------------------------------------------------------------------|
| `getProfile(string $name)`      | Returns the `Profile` with the given name, or throws an `InvalidProfileException` if it is not configured.             |
| `enable()` / `disable()`        | Enables or disables the bundle at runtime, overriding the [`enabled`](configuration.md#enabled) setting.               |
| `isEnabled()`                   | Whether the bundle is currently enabled.                                                                               |
| `getPassive()` / `getStealth()` | The global [`passive`](configuration.md#passive) and [`stealth`](configuration.md#stealth) settings.                   |
| `AntiSpam::getLastResult()`     | Static. The `AntiSpamFormResult` of the last processed form with a profile, or `null` if there was none.               |
| `AntiSpam::isSpam()`            | Static. Whether the last processed form violated any antispam rule, `false` if there was none.                         |

The enabled state and the last result are reset between requests, and between tests when the container is reset.

## Using the form types and validators without profiles

All components work standalone, without a profile. Add [`HoneypotType`](form/honeypot.md) and
[`SubmitTimerType`](form/submit_timer.md) to a form like any other field, and apply the
[validators](features.md#validators) as constraints on your own classes. Standalone validators follow the global
[`passive`](configuration.md#passive) and [`stealth`](configuration.md#stealth) settings unless overridden on the
constraint. Standalone form types follow the global `stealth` setting, but do not honor global `passive` mode without a
profile; apply a passive profile to the containing form if their errors should not invalidate the submission.
