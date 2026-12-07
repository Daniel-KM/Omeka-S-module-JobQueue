<?php declare(strict_types=1);

namespace JobQueue\Form;

use Laminas\Form\Element;
use Laminas\Form\Form;

class ConfigForm extends Form
{
    public function init(): void
    {
        $this
            ->add([
                'name' => 'jobqueue_limit_default',
                'type' => Element\Number::class,
                'options' => [
                    'label' => 'Maximum running jobs without group (0 for unlimited)', // @translate
                    'info' => 'A limit applies to all the jobs of all modules, including the long imports, so a quick job may wait a long time.', // @translate
                ],
                'attributes' => [
                    'id' => 'jobqueue_limit_default',
                    'min' => 0,
                    'step' => 1,
                ],
            ])
            ->add([
                'name' => 'jobqueue_limit_heavy',
                'type' => Element\Number::class,
                'options' => [
                    'label' => 'Maximum running heavy jobs: tiles, derivatives, ocr, imports, backups (0 for unlimited)', // @translate
                ],
                'attributes' => [
                    'id' => 'jobqueue_limit_heavy',
                    'min' => 0,
                    'step' => 1,
                ],
            ])
            ->add([
                'name' => 'jobqueue_limit_index',
                'type' => Element\Number::class,
                'options' => [
                    'label' => 'Maximum running jobs of indexation (0 for unlimited)', // @translate
                ],
                'attributes' => [
                    'id' => 'jobqueue_limit_index',
                    'min' => 0,
                    'step' => 1,
                ],
            ])
            ->add([
                'name' => 'jobqueue_limit_remote',
                'type' => Element\Number::class,
                'options' => [
                    'label' => 'Maximum running jobs calling a remote service: ai, external thumbnails (0 for unlimited)', // @translate
                ],
                'attributes' => [
                    'id' => 'jobqueue_limit_remote',
                    'min' => 0,
                    'step' => 1,
                ],
            ]);

        $inputFilter = $this->getInputFilter();
        foreach (['jobqueue_limit_default', 'jobqueue_limit_heavy', 'jobqueue_limit_index', 'jobqueue_limit_remote'] as $name) {
            $inputFilter->add(['name' => $name, 'required' => false]);
        }
    }
}
