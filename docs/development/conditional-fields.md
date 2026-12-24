# Conditional form fields

A field that depends on another field declares it. One shared script shows,
hides and requires the field in the browser. The model enforces the
requirement on save. Do not write a show-and-hide handler in a page script.

`conditional-fields-audit.md` lists the fields that depend on another field,
and which of them use this rule.

## In the form

`FOGPageRender::fieldWhen()` builds the attributes. Pass its text in the raw
attribute argument of the helper that makes the input, as with `fogField()`:

```php
self::makeInput(
    'form-control', 'realm', _('Realm'), 'text', 'realm', $realm,
    false, false, -1, -1,
    self::fieldWhen(['kerberos' => ['checked']], ['kerberos' => ['checked']])
)
```

The first argument says when the field shows. The second says when it is
required. Leave the second out for an optional field. Pass `[]` first for a
field that always shows.

A plugin hook is not a page. It calls the same helper as a static:

```php
\FOG\Base\FOGPage::fieldWhen(['kerberos' => ['checked']])
```

The rules:

- Each key is the `id` of a controller. With more than one key, all the keys
  must match (AND).
- A list of rule sets means that any one of them may match (OR):
  `[['type' => 'cname'], ['type' => 'host', 'v6' => '']]`.
- A controller's condition is one of three things. A list of the values that
  match. `['not' => [values]]`, which matches any other value. `['min' => n]`,
  which matches a number that is `n` or more. "Not empty" is
  `['not' => ['']]`, and "empty" is `['']`.
- The value of a checkbox or a radio button is `checked` or `unchecked`. The
  value of another form control is its form value. A multiple select matches
  when one selected option is in the list.
- A controller that is not a form control states its value in `data-value`.
  Image edit does this: the engine is a `<span>`, because it cannot change.
- The third argument of `fieldWhen()` says when the field is enabled. While it
  does not hold, the field is disabled and does not post. Use it when a posted
  value would be wrong, or when the page shows a disabled value on purpose.
  Show and enable are separate.
- On a form control, a show rule hides the control's `.row`, which is what
  `formFields()` draws around each field. Put one conditional field in a row.
- On any other element, a show rule hides that element, and an enable rule
  disables the form controls inside it. Use this for a section or a table.
- A field in a hidden section is not required.
- A hidden field keeps its value and still posts it. The script never clears
  a field. It takes `required` off a hidden field, and puts it back when the
  field shows.
- The script owns `required` and the row's `d-none` on a field with a rule,
  and `disabled` on a field with an enable rule. A `required` or `disabled`
  that the page rendered comes back when the rule allows it. A page script
  that sets one of them loses it at the next change. Put the condition in the
  rule instead.
- A rule reads the controller's value, not whether the controller shows. If B
  depends on A, and C depends on B, name both A and B in the rule of C.
- When a controller is not on the page, the field shows and the rule does not
  require it. A plugin can remove a field, and that must not hide another.

`management/js/fog/fog.conditional.fields.js` does this on every signed-in
page. It evaluates a form when the page loads, when any field changes, when a
form resets, and when a form arrives later by AJAX or in a modal. A page has
nothing to call. A script that sets a controller must trigger `change`, as it
must for any other handler.

## In the model

The browser rule is a convenience. The API and a direct POST skip it. A field
that must not be empty also needs a rule in its model:

```php
protected $databaseFieldsRequiredWhen = [
    'kerberosRealms' => ['kerberos' => [1]]
];
```

Both names are the model's own field names, the keys of `$databaseFields`, not
the form's ids. A checkbox is stored as `0` or `1`, so list `1` here and
`checked` in the form.

The model takes the same shapes as the form: a list of values, `not`, `min`,
and a list of rule sets.

`FOGController::save()` throws `\InvalidArgumentException` with code 400 when
the rule holds and the field is empty. The message names the field. Empty means
what it means for `$databaseFieldsRequired`: null, a blank string, or for a
foreign key anything below 1. `0` is a value.

A new row is always checked. A loaded row is checked only when the caller set
the field or one of its controllers. So a stored row that already breaks a rule
still takes a write of another field, and a host can still check in. An object
with an id that `load()` did not find is checked like a new row.

Before you add a rule to a model, check these:

- The rule covers every caller of `save()`: a page, the API, an import, a
  daemon and a service endpoint.
- `save()` throws, so a caller that only tests for `false` needs a `catch`.
- A bulk write does not call `save()`: a manager's `update()` and
  `insertBatch()`. Check the rule there too when a form uses one.
- A new object reads a field that nobody set as an empty value, not as the
  column's default. If the default is a value that must match, list `''` too.
- A model with its own `save()` runs its code before `parent::save()` checks
  the rule. If that code writes something, call `$this->assertRequiredWhen()`
  first.
