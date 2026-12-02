<?php

declare(strict_types=1);

namespace SmolCms\Service\Validation;


use ReflectionAttribute;
use ReflectionObject;
use SmolCms\Data\ValidationResult;
use SmolCms\Service\Core\ServiceResolver;
use SmolCms\Service\Validation\Attribute\PropertyValidationAttribute;
use SmolCms\Service\Validation\Attribute\ValidateObject;
use SmolCms\Service\Validation\Attribute\ValidationAttribute;

class Validator
{
    public function __construct(private ServiceResolver $serviceResolver)
    {
    }

    public function validate(object $objectToValidate): ValidationResult
    {
        $isValid = true;
        $messages = [];
        $context = new ValidationContext($objectToValidate, $this->serviceResolver);
        $refObject = new ReflectionObject($objectToValidate);
        foreach ($refObject->getProperties() as $reflectionProperty) {
            $propertyValue = $reflectionProperty->getValue($objectToValidate);

            $reflectionAttributes = $reflectionProperty->getAttributes(
                name: ValidationAttribute::class,
                flags: ReflectionAttribute::IS_INSTANCEOF
            );

            foreach ($reflectionAttributes as $reflectionAttribute) {
                $attribute = $reflectionAttribute->newInstance();
                if ($attribute instanceof ValidateObject) {
                    if ($propertyValue === null) {
                        continue;
                    }
                    $nestedValidationResult = $this->validate($propertyValue);
                    $isPropertyValid = $nestedValidationResult->isValid();
                    $isValid = $isValid && $isPropertyValid;
                    if (!$isPropertyValid) {
                        $messages[$reflectionProperty->getName()] = $nestedValidationResult->getMessages();
                    }
                } elseif ($attribute instanceof PropertyValidationAttribute) {
                    $isPropertyValid = $attribute->validate(
                        value: $propertyValue,
                        context: $context,
                    );
                    $isValid = $isValid && $isPropertyValid;
                    if (!$isPropertyValid) {
                        $messages[$reflectionProperty->getName()] =
                            'Failed validation: ' . array_last(explode('\\', $attribute::class))
                            . ' - ' . $attribute->getErrorMessage();
                    }
                }
            }
        }

        return new ValidationResult(isValid: $isValid, messages: $messages);
    }
}
