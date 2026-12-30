# Thelia Twig

## Installation

### Manually

* Copy the module into ```<thelia_root>/local/modules/``` directory and be sure that the name of the module is TwigEngine.
* Activate it in your thelia administration panel

### Composer

Add it in your main thelia composer.json file

```
composer require thelia/twig-engine-module:0.0.1
```

## Messages edited in the back office

An e-mail subject or body stored in database only uses the Twig functions, filters and objects `InlineTemplatePolicy` lists. `php Thelia mail:check-messages` lists the stored messages that use a tag, a filter or a function they may not. A setting marked as protected is refused too, except the name and the contact details of the shop. To allow one more function, filter or class, a project or a module declares a service implementing `TwigEngine\Template\Security\InlineTemplateAllowanceInterface`, which is found by its interface:

```php
final class MessageAllowance implements InlineTemplateAllowanceInterface
{
    public function getAllowedFunctions(): iterable
    {
        return ['my_function'];
    }

    public function getAllowedFilters(): iterable
    {
        return [];
    }

    public function getAllowedClasses(): iterable
    {
        return [];
    }
}
```
