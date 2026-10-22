<?php declare(strict_types=1);

namespace Magesync\Command;

use Symfony\Component\Console\Exception\InvalidArgumentException;
use Symfony\Component\Console\Question\ChoiceQuestion;

/**
 * A multiple choice question with numbered options. The answer can be numbers, names or both: "0", "1,2" or
 * "magento,2". The answer is the list of chosen names.
 */
final class NumberedChoice
{
    /**
     * @param array<string, string> $options Name => label, in the order to show
     */
    public static function multiple(string $question, array $options, string $default): ChoiceQuestion
    {
        $names = array_keys($options);
        $labels = array_values($options);
        $defaultNumbers = implode(',', array_map(
            fn ($name) => (string) array_search($name, $names, true),
            array_map('trim', explode(',', $default))
        ));

        $choice = new ChoiceQuestion($question, $labels, $defaultNumbers);
        $choice->setMultiselect(true);
        $choice->setValidator(function ($answer) use ($names): array {
            $chosen = [];
            foreach (array_filter(array_map('trim', explode(',', (string) $answer)), 'strlen') as $part) {
                if (ctype_digit($part) && isset($names[(int) $part])) {
                    $chosen[] = $names[(int) $part];
                } elseif (in_array($part, $names, true)) {
                    $chosen[] = $part;
                } else {
                    throw new InvalidArgumentException(sprintf('"%s" is not one of the options.', $part));
                }
            }
            if ($chosen === []) {
                throw new InvalidArgumentException('Choose at least one option.');
            }

            return array_values(array_unique($chosen));
        });

        return $choice;
    }
}
