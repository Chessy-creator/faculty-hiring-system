<?php
/** Paper-form section order, independent of the criteria table's auto-increment IDs.
 * Unknown active criteria are retained in an additional section rather than dropped.
 */
final class DemoTeachingRubric
{
    private const SECTIONS = [
        'I. Communication Skills' => [
            'Voice Projection (distance reached)',
            'Voice Modulation (pleasantness of voice quality)',
            'Diction / Pronunciation',
            'Grammar / Syntax',
            'Understandability',
            'Penmanship / Legibility',
            'Board Management',
            'Use of visual aids and other teaching aids',
            'Eye contact and rapport',
        ],
        'II. Teaching Effectiveness' => [
            'Preparedness',
            'Ability to present subject matter clearly and systematically',
            'Ability to solicit and/or answer questions satisfactorily',
            'Capability to relate subject matter to real life situations',
            'Teaching methods and techniques',
        ],
        'III.' => ['Physical appearance', 'Behavior'],
        'IV. Technical Competence' => ['Technical Competence'],
    ];

    public static function grouped(array $criteria): array
    {
        if (array_filter($criteria, static fn($row)=>!empty($row['rubric_category']))) {
            $groups=[];
            foreach($criteria as $row){$label=$row['rubric_category']??'Additional Criteria';
                if(!$groups || $groups[count($groups)-1]['label']!==$label)$groups[]=['label'=>$label,'rows'=>[]];
                $groups[count($groups)-1]['rows'][]=$row;
            }
            return $groups;
        }
        $remaining = [];
        foreach ($criteria as $row) {
            $key = strtolower(trim((string)($row['name'] ?? '')));
            $remaining[$key][] = $row;
        }
        $groups = [];
        foreach (self::SECTIONS as $section => $names) {
            $group = [];
            foreach ($names as $name) {
                $key = strtolower(trim($name));
                foreach ($remaining[$key] ?? [] as $row) $group[] = $row;
                unset($remaining[$key]);
            }
            if ($group) $groups[] = ['label' => $section, 'rows' => $group];
        }
        $other = [];
        foreach ($remaining as $rows) foreach ($rows as $row) $other[] = $row;
        if ($other) $groups[] = ['label' => 'Additional Active Criteria', 'rows' => $other];
        return $groups;
    }
}
