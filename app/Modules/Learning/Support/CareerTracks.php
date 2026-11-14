<?php

namespace App\Modules\Learning\Support;

/**
 * Target roles a student can prepare for. Each role lists the course topics that build it (matched against
 * course titles) and the skills employers expect that a syllabus rarely covers (used for "additional learning").
 */
final class CareerTracks
{
    /**
     * @var array<string, array{label: string, summary: string, courses: array<string, int>, skills: list<string>}>
     *                                                                                                              courses: title keyword => weight
     */
    public const TRACKS = [
        'software_developer' => [
            'label' => 'Software developer',
            'summary' => 'Builds web and mobile applications and back-end services.',
            'courses' => ['programming' => 3, 'data structures' => 3, 'algorithms' => 3, 'database' => 3, 'software engineering' => 2, 'operating systems' => 2, 'web' => 2, 'object oriented' => 2, 'computer networks' => 1],
            'skills' => ['Git and GitHub', 'REST APIs', 'SQL queries', 'one web framework', 'unit testing', 'a deployed portfolio project'],
        ],
        'data_analyst' => [
            'label' => 'Data analyst',
            'summary' => 'Turns data into reports and decisions.',
            'courses' => ['mathematics' => 2, 'statistics' => 3, 'probability' => 3, 'database' => 3, 'python' => 3, 'big data' => 2, 'machine learning' => 2, 'analytics' => 3],
            'skills' => ['Excel / Google Sheets', 'SQL', 'Python pandas', 'Power BI or Tableau', 'basic statistics', 'a data story portfolio'],
        ],
        'ml_engineer' => [
            'label' => 'AI / ML engineer',
            'summary' => 'Builds and deploys machine-learning models.',
            'courses' => ['machine learning' => 3, 'artificial intelligence' => 3, 'deep learning' => 3, 'python' => 2, 'mathematics' => 2, 'algorithms' => 2, 'data structures' => 1, 'big data' => 1],
            'skills' => ['NumPy and scikit-learn', 'PyTorch or TensorFlow', 'model evaluation', 'Kaggle practice', 'deploying a model as an API'],
        ],
        'cloud_devops' => [
            'label' => 'Cloud / DevOps engineer',
            'summary' => 'Runs applications reliably on cloud platforms.',
            'courses' => ['cloud' => 3, 'computer networks' => 3, 'operating systems' => 3, 'security' => 2, 'big data' => 1, 'software engineering' => 1],
            'skills' => ['Linux command line', 'Docker', 'CI/CD pipelines', 'one cloud (AWS, Azure or GCP)', 'networking basics', 'infrastructure as code'],
        ],
        'business_analyst' => [
            'label' => 'Business analyst',
            'summary' => 'Bridges business needs and technology or operations.',
            'courses' => ['management' => 3, 'marketing' => 2, 'finance' => 2, 'accounting' => 2, 'economics' => 2, 'statistics' => 2, 'database' => 1, 'business' => 3],
            'skills' => ['Excel modelling', 'SQL basics', 'requirement documents', 'presentations', 'case-study practice'],
        ],
    ];

    /**
     * @return array<string, string> key => label
     */
    public static function options(): array
    {
        return array_map(fn (array $t): string => $t['label'], self::TRACKS);
    }

    public static function exists(string $key): bool
    {
        return isset(self::TRACKS[$key]);
    }

    /**
     * Weight of a course for the track (0 when unrelated).
     */
    public static function weight(string $track, string $courseTitle): int
    {
        $title = mb_strtolower($courseTitle);
        $weight = 0;

        foreach (self::TRACKS[$track]['courses'] as $keyword => $w) {
            if (str_contains($title, $keyword)) {
                $weight = max($weight, $w);
            }
        }

        return $weight;
    }
}
