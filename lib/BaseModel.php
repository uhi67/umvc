<?php
/** @noinspection PhpIllegalPsrClassPathInspection */

namespace educalliance\umvc;

use DateTime;
use DateTimeInterface;
use Exception;
use JsonSerializable;
use ReflectionClass;
use ReflectionException;
use ReflectionProperty;

/**
 * Basic data model (without database connection).
 * Model is the derived class of this.
 *
 * Implements
 *  - basic attribute handling
 *  - attribute labels
 *  - mass attribute assign
 *  - validation
 *
 * @property array $attributes -- all attribute values indexed by attribute name {@see self::getAttributes()}
 * @property-read array $errors -- field-name indexed array of numeric indexed error messages {@see self::getErrors()}
 * @property-read string $friendlyErrors -- all errors as a single string {@see self::getFriendlyErrors()}
 * @package UMVC Simple Application Framework
 */
class BaseModel extends Component implements JsonSerializable
{
    // These constants are used in validators
    const VALID_EMAIL = '/^\w+[\w\-.]*@\w+[\w\-.]+$/';
    const VALID_URL = '/^(https?|ftp):\/\/[^\s\/$.?#].\S*$/iS';

    /** @var array[] $_attributes -- attributes are memory-cached */
    private static array $_attributes = [];

    /** @var array[] $_errors -- validation errors indexed by field-name */
    private array $_errors = [];

    /**
     * Returns the list of all attribute names of the model.
     * This database-less model implementation returns names of public properties of the class.
     *
     * @return array list of attribute names.
     * @throws Exception
     */
    public static function attributes(): array
    {
        if (array_key_exists(static::class, self::$_attributes)) {
            return self::$_attributes[static::class];
        }
        $class = new ReflectionClass(static::class);
        $names = array();
        foreach ($class->getProperties(ReflectionProperty::IS_PUBLIC) as $property) {
            if (!$property->isStatic()) {
                $names[] = $property->getName();
            }
        }
        self::$_attributes[static::class] = $names;
        return $names;
    }

    /**
     * Returns a value indicating whether the model has an attribute with the specified name.
     *
     * @param string $name the name of the attribute
     *
     * @return bool whether the model has an attribute with the specified name.
     * @throws Exception
     */
    public static function hasAttribute(string $name): bool
    {
        Assertions::assertString($name);
        return in_array($name, static::attributes(), true);
    }

    /**
     * ## Must return the attribute labels.
     * Attribute labels are mainly used for display purpose
     * Order of labels is the default order of fields.
     * The default implementation returns an empty array.
     * If a label is not defined, the humanised field-name will be used (converted to uppercase words).
     *
     * For getting label for a specific attribute, see {@see attributeLabel()}
     *
     * @return array attribute labels (name => label)
     */
    public static function attributeLabels(): array
    {
        return [];
    }

    /**
     * Returns the text label for the specified attribute.
     *
     * The label definitions are returned by {@see attributeLabels()}.
     * If a label is not defined:
     * - _id postfix is omitted.
     * - only the first part of any .-composition is used
     * - or the humanized field-name will be used (converted to uppercase words).
     *
     * @param string|null $attribute the attribute name
     * @return string the attribute label
     * @throws Exception
     * @see attributeLabels()
     */
    public static function attributeLabel(?string $attribute): string
    {
        $labels = static::attributeLabels();
        if (isset($labels[$attribute])) {
            return $labels[$attribute];
        }
        if (str_ends_with($attribute ?? '', '_id')) {
            return static::attributeLabel(substr($attribute, 0, -3));
        }
        if ($p = strpos($attribute ?? '', '.')) {
            return static::attributeLabel(substr($attribute, 0, $p));
        }
        return AppHelper::humanize($attribute) ?? '';
    }

    /**
     * Must return the validation rules by fields.
     *
     * [field-name => [rule1, [rule2, params], ...], ...]
     *
     * The default implementation is empty.
     * Call _$model->{@see validate()}_ to perform the validation.
     * The rule may be a predefined rule or any user-defined method named `validateMyRule($fieldName, $params):bool`
     *
     * ### Predefined rules of Model:
     *
     * - 'mandatory' -- field is not null and not empty string
     * - 'nullable' -- empty value is stored as NULL
     * - ['default', value] -- always passes, replaces null value to default.
     * - 'defaultNow' -- for date/time fields, always passes, replaces null value to current timestamp.
     * - 'int' -- accepts any value is convertible into integer. Replaces the value with a valid integer.
     * - ['length', min, max]
     * - 'lowercase' -- always passes, converts to lowercase
     * - 'trim'  -- always passes, removes surrounding whitespaces
     * - ['pattern', pattern(s)] -- valid if at least one of RE patterns is valid (second level: all of them)
     * - ['between', lower, upper] -- valid value between (including) limits
     * - ['length', lower, upper] -- valid value length is between (including) limits
     * - 'email'
     * - 'url'
     * - 'unique' -- field or field names have to be unique in the table
     *
     * See {@see Model::validate()} to perform validation.
     */
    public static function rules(): array
    {
        return [];
    }

    /**
     * Returns the value of a property
     *
     * 0. If the property is a public class property, we won't get here
     * 1. 'ref.field' style references are supported (called from getAttributes) (not implemented in setter)
     * 2. getters are handled by the parent Component
     *
     * @param string $name the property name
     * @return mixed the property value
     * @throws Exception if the property is not defined
     * @throws ReflectionException
     */
    public function __get(string $name): mixed
    {
        // Reference composition (e.g. 'ref.name')
        if (strpos($name, '.')) {
            return ArrayHelper::getValue($this, $name);
        }
        // Other
        return parent::__get($name);
    }

    /**
     * Returns attribute values.
     *
     * @param array|null $names -- list of attributes whose value needs to be returned.
     * Default all attributes will be returned. (Can be read as '->attribute' property).
     *
     * @return array attribute values (name => value).
     * @throws ReflectionException
     * @throws Exception
     */
    public function getAttributes(?array $names = null): array
    {
        $values = [];
        if ($names === null) {
            $names = static::attributes();
        }
        foreach ($names as $name) {
            $values[$name] = $this->$name;
        }
        return $values;
    }

    /**
     * ## Sets the attribute values in a massive way
     *
     * Skips unknown attributes without error.
     * Does not refresh preloaded referenced models.
     *
     * Without `$attributeNames`, every attribute of the model can be written (including the primary key and fields like
     * `created_by`), so never pass unfiltered user input (e.g. `$_POST`) without a field list.
     * Use {@see loadFrom()} for user input.
     *
     * @param array $values -- associative attribute values (name => value) to be assigned to the model.
     * @param string[]|null $attributeNames -- if given, only these attributes are assigned, other values are skipped
     * without error (e.g. {@see safeAttributes()}). Default (null) is all attributes.
     * @return static
     *
     * @throws Exception
     * @see refreshRelated()
     * @see attributes()
     */
    public function setAttributes(array $values, ?array $attributeNames = null): static
    {
        $attributes = $this->attributes();
        if ($attributeNames !== null) {
            $attributes = array_intersect($attributes, $attributeNames);
        }
        $attributes = array_flip($attributes);
        foreach ($values as $name => $value) {
            if (isset($attributes[$name])) {
                /** @noinspection PhpVariableVariableInspection */
                $this->$name = $value;
            }
        }
        return $this;
    }

    /**
     * ## Sets the named attribute value.
     *
     * @param string $name the attribute name
     * @param mixed $value the attribute value.
     *
     * @throws Exception
     */
    public function setAttribute(string $name, mixed $value): void
    {
        Assertions::assertString($name);
        /** @noinspection PhpVariableVariableInspection */
        $this->$name = $value;
    }

    /**
     * Loads data of the source array, e.g. $_POST.
     *
     * Attributes that can be loaded (protection against mass assignment):
     *  - if `$attributeNames` is given: only the listed attributes;
     *  - otherwise in safe load mode (see {@see isSafeLoad()}, {@see App::$safeLoad}): only the safe attributes
     *    ({@see safeAttributes()}, by default the fields having rules);
     *  - otherwise (legacy mode, default for backward compatibility): all attributes.
     *
     * Other values of the source are skipped without error.
     *
     * @param array $source -- source array to load from
     * @param string|null $instanceName -- default is the table name of the Model
     * @param string[]|null $attributeNames -- explicit list of the attributes to load (overrides the safe load mode)
     *
     * @return bool -- the model data is loaded from the source
     * @throws Exception
     */
    public function loadFrom(array $source, ?string $instanceName = null, ?array $attributeNames = null): bool
    {
        if ($instanceName === null) {
            $instanceName = static::tableName();
        }
        if ($attributeNames === null && $this->isSafeLoad()) {
            $attributeNames = static::safeAttributes();
        }
        if ($instanceName === '' && !empty($source)) {
            $this->setAttributes($source, $attributeNames);
            return true;
        } elseif (isset($source[$instanceName])) {
            $this->setAttributes($source[$instanceName], $attributeNames);
            return true;
        }
        return false;
    }

    /**
     * Returns the names of the attributes that may be loaded from user input by {@see loadFrom()} in safe load mode.
     *
     * The default implementation returns the fields having (non-null) rules in {@see rules()}.
     * Override it to add fields without validation rules, or to exclude fields that have rules but must not be set
     * by the user.
     *
     * @return string[]
     */
    public static function safeAttributes(): array
    {
        $safe = [];
        foreach (static::rules() as $field => $def) {
            // Numeric keys are global rules; a null rule is an overridden (removed) one
            if (is_string($field) && $def !== null) {
                $safe[] = $field;
            }
        }
        return $safe;
    }

    /**
     * Returns true if {@see loadFrom()} loads only the safe attributes ({@see safeAttributes()}) by default.
     *
     * The default implementation returns the application setting {@see App::$safeLoad} (false if there is no
     * application). Override it to enable (or disable) the safe load mode for a single model.
     *
     * @return bool
     */
    protected function isSafeLoad(): bool
    {
        return App::$app->safeLoad ?? false;
    }

    /**
     * Inserts the field-name and its error message into $errors array.
     * If multiple field names are specified, all fields get the same error.
     *
     * @param string|array $fieldNames -- the name of the field or array of multiple field names
     * @param string $message ($1 is a placeholder for the field name)
     *
     * @return false -- always
     * @throws Exception
     */
    public function addError(string|array $fieldNames, string $message): false
    {
        if (!is_array($fieldNames)) {
            $fieldNames = [$fieldNames];
        }
        foreach ($fieldNames as $fieldName) {
            $message = str_replace('$1', $this->attributeLabel($fieldName), $message);
            if (!isset($this->_errors[$fieldName])) {
                $this->_errors[$fieldName] = [];
            }
            $this->_errors[$fieldName][] = $message;
        }
        return false;
    }

    public function hasError(): bool
    {
        return !empty($this->_errors);
    }

    /**
     * Returns the validation error messages of a field or all fields (default)
     *
     * @param string|null $fieldName
     *
     * @return array[] -- ['fieldName'=>['message', ...], ...], or ['message', ...] if a fieldName is specified
     */
    public function getErrors(?string $fieldName = null): array
    {
        if (!$fieldName) {
            return $this->_errors;
        }
        return $this->_errors[$fieldName] ?? [];
    }

    /**
     * Returns the validation error messages of a field or all fields (default) as a string
     *
     * @param string|null $fieldName
     * @return string
     */
    public function getFriendlyErrors(?string $fieldName = null): string
    {
        if (!$fieldName) {
            return implode('. ', array_map(function(array $errors, string $fieldname) {
                return $fieldname . ' ' . implode(', ', $errors);
            }, $this->_errors, array_keys($this->_errors)));
        }
        return $fieldName . ' ' . implode(', ', $this->_errors[$fieldName] ?? []);
    }

    public function resetErrors(): void
    {
        $this->_errors = array();
    }

    public function unsetErrors(string $fieldName): void
    {
        unset($this->_errors[$fieldName]);
    }

    /**
     * ## Validates the model data.
     *
     * Invalid data returns false and {@see Model::$errors} will contain the validation failures.
     *
     * The default implementation validates against user defined {see rules()}.
     * If you override it and want to use predefined rules as well, don't forget to call parent::validate()
     *
     * For syntax of rule definitions, and the list of built-in validation methods, see {@see Model::rules()}
     *
     * @param array|null $attributeNames -- if an array is specified, validates only given fields (ignores unknown field names)
     *
     * @return boolean -- true if data is valid and may be saved to the database.
     * @throws Exception
     */
    public function validate(?array $attributeNames = null): bool
    {
        $this->_errors = [];
        $valid = true;
        $rules = static::rules();
        foreach ($rules as $field => $def) {
            if ($def === null) {
                // Overridden rule can be null
                continue;
            }
            // Global rules (skipped if individual fields are specified in $attributeNames)
            if (is_numeric($field)) {
                if ($attributeNames) {
                    continue;
                }
                // Global rule is 'ruleName' or ['ruleName', arg1, arg2, ...]
                $ruleName = is_array($def) ? array_shift($def) : $def;
                Assertions::assertString($ruleName);
                $args = is_array($def) ? $def : [];
                $functionName = 'validate' . AppHelper::camelize($ruleName);
                if (!is_callable([$this, $functionName])) {
                    throw new Exception("Validator function `$functionName` is missing");
                }
                if (!call_user_func_array([$this, $functionName], array_merge([null], $args))) {
                    $valid = false;
                }
            } else {
                if (!$attributeNames || is_array($attributeNames) && in_array($field, $attributeNames)) {
                    $valid = $this->validate_rules($field, $def) && $valid; // Order is important!
                }
            }
        }
        return $valid;
    }

    /**
     * @param string $fieldName
     * @param array $def -- array of multiple rules to validate against
     *
     * @return bool
     * @throws Exception
     */
    public
    function validate_rules(
        string $fieldName,
        array $def
    ): bool {
        $valid = true;
        Assertions::assertArray($def);
        foreach ($def as $rule) {
            $ruleName = is_array($rule) ? $rule[0] : $rule;
            try {
                $valid = ($valid1 = $this->validate_rule($fieldName, $rule)) && $valid;
            } catch (Exception $e) {
                throw new Exception('Invalid rule ' . $ruleName . ': ' . $e->getMessage(), 0, $e);
            }
            $ruleName = is_array($rule) ? array_shift($rule) : $rule;
            if (!$valid1 && $ruleName == 'mandatory') {
                break;
            } // If mandatory failed, no more check.
        }
        return $valid;
    }

    /**
     * Validates a field against a rule definition
     *
     * @param string $fieldName
     * @param array|string $rule -- rule-name or array(ruleName, params...)
     *
     * @return bool
     * @throws Exception
     */
    public function validate_rule(string $fieldName, array|string $rule): bool
    {
        $ruleName = is_array($rule) ? array_shift($rule) : $rule;
        $functionName = 'validate' . AppHelper::camelize($ruleName);
        if (!ctype_alnum($functionName)) {
            throw new Exception("Invalid validator rule: `$ruleName`.");
        }
        $args = is_array($rule) ? $rule : array();
        if (!is_callable(array($this, $functionName))) {
            throw new Exception("Validator function `$functionName` is missing");
        }
        if (!call_user_func_array(array($this, $functionName), array_merge(array($fieldName), $args))) {
            return false;
        }
        return true;
    }

    /**
     * Validates a scalar or array length
     *
     * @param string $fieldName
     * @param int $minlength -- 0 or null to skip check
     * @param int|null $maxlength -- 0 or null to skip check
     *
     * @return bool
     * @throws Exception
     */
    public function validateLength(string $fieldName, int $minlength = -1, ?int $maxlength = null): bool
    {
        if ($minlength === -1) {
            throw new Exception('Missing min length argument in length validator rule');
        }
        /** @noinspection PhpVariableVariableInspection */
        $value = $this->$fieldName;
        if ($value === null) {
            return true;
        }

        if (is_array($value)) {
            if ($maxlength && count($value) > $maxlength) {
                return $this->addError(
                    $fieldName,
                    App::l('umvc', 'must have at most {$maxlen} elements', ['maxlen' => $maxlength])
                );
            }
            if ($minlength && count($value) < $minlength) {
                return $this->addError(
                    $fieldName,
                    App::l('umvc', 'must have at least {$minlen} elements', ['minlen' => $minlength])
                );
            }
            return true;
        }

        if (!is_scalar($value)) {
            return $this->addError($fieldName, '$1 is not a scalar');
        }
        if ($maxlength && strlen($value) > $maxlength) {
            return $this->addError(
                $fieldName,
                App::l('umvc', 'must be at most {$maxlen} characters long', ['maxlen' => $maxlength])
            );
        }
        if ($minlength && strlen($value) < $minlength) {
            return $this->addError(
                $fieldName,
                App::l('umvc', 'must be at least {$minlen} characters long', ['minlen' => $minlength])
            );
        }
        return true;
    }

    /**
     * ## Validates any integer-like string
     * - Ignores empty string and null
     * - Accepts float if not exceeds PHP_INT_MAX and converts (truncates) to string
     * - Accepts also boolean and converts to 0/1
     * - Converts to string
     *
     * @param string $fieldName
     *
     * @return bool
     * @throws Exception
     */
    public function validateInt(string $fieldName): bool
    {
        if ($this->$fieldName == '') {
            $this->$fieldName = null;
        }
        $value = $this->$fieldName;
        if ($value === null) {
            return true;
        }
        if (is_int($value)) {
            /** @noinspection PhpVariableVariableInspection */
            $this->$fieldName = (string)$value;
            return true;
        }
        if (is_numeric($value) && is_float($value + 0)) {
            /** @noinspection PhpVariableVariableInspection */
            $this->$fieldName = number_format(floor($value), 0, '', '');
            return true;
        }
        if (is_bool($value)) {
            /** @noinspection PhpVariableVariableInspection */
            $this->$fieldName = ($value ? '1' : '0');
            return true;
        }
        if (!is_string($value) || !preg_match('~^((:?+|-)?[0-9]+)$~', $value)) {
            return $this->addError($fieldName, App::l('umvc', 'is invalid integer'));
        }
        return true;
    }

    /**
     * Converts a string to lowercase
     *
     * Always passes
     *
     * @param string $fieldName
     *
     * @return bool
     * @throws Exception
     */
    public function validateLowercase(string $fieldName): bool
    {
        /** @noinspection PhpVariableVariableInspection */
        $value = $this->$fieldName;
        if ($value === null) {
            return true;
        }
        if (!is_string($value)) {
            return true;
        }
        /** @noinspection PhpVariableVariableInspection */
        $this->$fieldName = strtolower($value);
        return true;
    }

    /**
     * Trims whitespaces
     *
     * @param string $fieldName
     *
     * @return boolean
     * @throws Exception
     */
    function validateTrim(string $fieldName): bool
    {
        /** @noinspection PhpVariableVariableInspection */
        $value = $this->$fieldName;
        if ($value === null) {
            return true;
        }
        if (!is_string($value)) {
            return true;
        }
        /** @noinspection PhpVariableVariableInspection */
        $this->$fieldName = trim($value);
        return true;
    }

    /**
     * If the value is empty, defaults to the current timestamp.
     * Fails if not a datetime
     *
     * @param string $fieldName
     *
     * @return bool
     * @throws Exception
     */
    public function validateDefaultNow(string $fieldName): bool
    {
        /** @noinspection PhpVariableVariableInspection */
        $value = $this->$fieldName;
        if ($value instanceof DateTime) {
            return true;
        }
        if ($value === null || $value === '') {
            /** @noinspection PhpVariableVariableInspection */
            $this->$fieldName = new DateTime();
            return true;
        }
        return $this->validateDatetime($fieldName);
    }

    /**
     * ## Validates a field using a preg pattern (use // delimiters)
     *
     * Field type must be string or convertible to string
     * Null values always pass!
     *
     * @param string $field
     * @param string $pattern
     * @param string|null $customMessage
     *
     * @return bool
     * @throws Exception
     */
    public function validatePattern(string $field, string $pattern, ?string $customMessage = null): bool
    {
        $value = $this->$field;
        if (is_null($value)) {
            return true;
        }
        try {
            if (preg_match($pattern, $value) == 1) {
                return true;
            }
            return $this->addError($field, $customMessage ?: 'has invalid format');
        } catch (Exception $e) {
            throw new Exception(sprintf('Field `%s`: %s', $field, $e->getMessage()), 0, $e);
        }
    }

    /**
     * Validates a field with a set of valid values
     * Null values always pass!
     *
     * @param string $field
     * @param array $values -- valid values
     * @param string|null $customMessage
     * @return bool
     * @throws Exception
     */
    public function validateIn(string $field, array $values, ?string $customMessage = null): bool
    {
        $value = $this->$field;
        if (is_null($value)) {
            return true;
        }
        try {
            if(in_array($value, $values)) {
                return true;
            }
            return $this->addError($field, $customMessage ?: 'is invalid');
        } catch (Exception $e) {
            throw new Exception(sprintf('Field `%s`: %s', $field, $e->getMessage()), 0, $e);
        }
    }

    /**
     * ## OR - Validates a field using multiple preg patterns (use // delimiters)
     *
     * Field type must be string or convertible to string
     * Null values always pass!
     * If any of the patterns passes, the validation passes.
     *
     * @param string $field
     * @param string[] $patterns
     * @param string|null $customMessage
     *
     * @return bool
     * @throws Exception
     */
    public function validatePatterns(string $field, array $patterns, ?string $customMessage = null): bool
    {
        $value = $this->$field;
        if (is_null($value)) {
            return true;
        }
        try {
            Assertions::assertArray($patterns);
            foreach ($patterns as $pattern) {
                Assertions::assertString($pattern);
                if (preg_match($pattern, $value) == 1) {
                    return true;
                }
            }
            return $this->addError($field, $customMessage ?: App::l('umvc', 'has invalid format'));
        } catch (Exception $e) {
            throw new Exception(sprintf('Field `%s`: %s', $field, $e->getMessage()), 0, $e);
        }
    }

    /**
     * Checks if the field value is not empty
     *
     * @param string $fieldName
     *
     * @return boolean
     * @throws Exception
     */
    public function validateMandatory(string $fieldName): bool
    {
        $value = $this->$fieldName;
        if ($value !== false && empty($value)) {
            return $this->addError($fieldName, App::l('umvc', 'is mandatory'));
        }
        return true;
    }

    /**
     * Converts empty string to null.
     * Always passes.
     *
     * @param string $fieldName
     * @return true
     */
    public function validateNullable(string $fieldName): true
    {
        $value = $this->$fieldName;
        if ($value === '') {
            $this->$fieldName = null;
        }
        return true;
    }

    /**
     * Checks if the field value is between given limits (including)
     * null limits are ignored
     *
     * @param string $fieldName
     * @param mixed $min
     * @param mixed|null $max
     *
     * @return boolean
     * @throws Exception
     */
    public function validateBetween(string $fieldName, mixed $min, mixed $max = null): bool
    {
        /** @noinspection PhpVariableVariableInspection */
        $value = $this->$fieldName;
        if (is_null($value)) {
            return true;
        }
        $valid = ($min === null || $value >= $min) && ($max === null || $value <= $max);
        return $valid || $this->addError(
                $fieldName,
                App::l('umvc', 'must be between {$min} and {$max}', ['min' => $min, 'max' => $max])
            );
    }

    /**
     * Special validator which always passes.
     * Modifies empty values to given default.
     *
     * @param string $fieldName
     * @param mixed $default -- can also be a callable($model)
     *
     * @return true
     */
    public function validateDefault(string $fieldName, mixed $default): true
    {
        /** @noinspection PhpVariableVariableInspection */
        $value = $this->$fieldName;
        if (empty($value)) {
            /** @noinspection PhpVariableVariableInspection */
            $this->$fieldName = is_callable($default) ? call_user_func($default, $this) : $default;
        }
        return true;
    }

    /**
     * Validates field as e-mail address
     *
     * @param string $fieldName
     *
     * @return bool
     * @throws Exception
     */
    public function validateEmail(string $fieldName): bool
    {
        return $this->validatePattern($fieldName, self::VALID_EMAIL, 'is invalid e-mail address');
    }

    /**
     * Validates field as url address
     *
     * @param string $fieldName
     *
     * @return bool
     * @throws Exception
     */
    public function validateUrl(string $fieldName): bool
    {
        return $this->validatePattern($fieldName, self::VALID_URL, 'is invalid url address');
    }

    /**
     * Validates field as e-mail OR url address
     *
     * @param string $fieldName
     *
     * @return bool
     * @throws Exception
     */
    public function validateEmailOrUrl(string $fieldName): bool
    {
        return $this->validatePatterns(
            $fieldName,
            [self::VALID_URL, self::VALID_EMAIL],
            'is invalid url or e-mail address'
        );
    }

    /**
     * @param string $fieldName
     *
     * @return bool
     * @throws Exception
     */
    public function validateDate(string $fieldName): bool
    {
        if ($this->$fieldName == '') {
            $this->$fieldName = null;
        }
        $value = $this->$fieldName;
        if ($value === null) {
            return true;
        }
        if ($value instanceof DateTime) {
            return true;
        }
        $formats = ['Y-m-d', 'm/d/Y', 'd/m/Y', 'd.m.Y', 'Y. m. d.', 'Y.m.d.', 'Y.m.d'];
        foreach ($formats as $format) {
            $value1 = DateTime::createFromFormat($format, $value);
            if ($value1) {
                break;
            }
        }
        if ($value1 !== false) {
            $value1->setTime(0, 0);
            $this->$fieldName = $value1;
            return true;
        }
        return $this->addError($fieldName, App::l('umvc', 'is invalid date'));
    }

    /**
     * Validates several datetime formats.
     * Replaces value with a DateTime object
     *
     * @param string $fieldName
     *
     * @return bool
     * @throws Exception
     */
    public function validateDatetime(string $fieldName): bool
    {
        if ($this->$fieldName == '') {
            $this->$fieldName = null;
        }
        $value = $this->$fieldName;
        if ($value === null) {
            return true;
        }
        if ($value instanceof DateTime) {
            return true;
        }
        Assertions::assertString($value);
        $formats = array(
            DateTimeInterface::ATOM,
            'Y-m-d H:i:s',
            'Y-m-d H:i',
            'Y.m.d. H:i:s',
            'd-M-y H:i:s',
            'Y.m.d. H:i',
            'd-M-y H:i',
            'Y.m.d.',
            'd-M-y',
            'Y. m. d. H:i',
            'Y. m. d.'
        );
        foreach ($formats as $i => $format) {
            $v = DateTime::createFromFormat($format, $value);
            if ($v !== false) {
                if ($i > 6) {
                    $v->setTime(0, 0);
                }
                break;
            }
        }
        if ($v !== false) {
            /** @noinspection PhpVariableVariableInspection */
            $this->$fieldName = $v;
            return true;
        }
        return $this->addError($fieldName, App::l('umvc', 'is invalid date and time'));
    }

    /**
     * ## Converts the model into an array
     *
     * If `$recursive` is true, embedded objects will also be converted into arrays.
     *
     * @param array|null $fields the fields being requested. If empty, all attributes
     * @param bool $recursive whether to recursively return array representation of embedded objects.
     *
     * @return array the associative array representation of the object
     * @throws ReflectionException
     * @throws Exception
     */
    public function toArray(?array $fields = null, bool $recursive = false): array
    {
        if (!$fields) {
            $fields = static::attributes();
        }
        $data = [];
        foreach ($fields as $field) {
            $data[$field] = $this->$field;
        }
        return $recursive ? ArrayHelper::toArray($data) : $data;
    }

    /**
     * Serializes model data for json_encode
     *
     * @return array
     * @throws ReflectionException
     */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }

    /**
     * Field is safe to use if got from the end-user
     *
     * @param $field
     * @return bool
     * @see safeAttributes()
     */
    public function isSafe($field): bool
    {
        return in_array($field, static::safeAttributes(), true);
    }
}
