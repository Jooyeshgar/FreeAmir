<?php

namespace App\View\Components;

use App\Services\SelectOptionService;
use Illuminate\Contracts\View\View;
use Illuminate\View\Component;

class SelectBox extends Component
{
    public ?string $url;

    public array $options;

    public string $class;

    public string $placeholder;

    public bool $selectableGroups;

    public bool $disabled;

    public ?string $hint;

    public ?string $hint2;

    public array $finalLocalOptions;

    /**
     * Create a new component instance.
     */
    public function __construct(
        ?string $url = null,
        array $options = [],
        string $class = '',
        string $placeholder = 'Select an option',
        bool $selectableGroups = false,
        bool $disabled = false,
        ?string $hint = null,
        ?string $hint2 = null,
        public ?string $headerLabel = null
    ) {
        $this->url = $url;
        $this->options = $options;
        $this->class = $class;
        $this->placeholder = $placeholder;
        $this->selectableGroups = $selectableGroups;
        $this->disabled = $disabled;
        $this->hint = $hint;
        $this->hint2 = $hint2;

        $this->finalLocalOptions = $this->prepareLocalOptions();
    }

    /**
     * Prepare the local options with grouping.
     */
    protected function prepareLocalOptions(): array
    {
        $finalLocalOptions = [];

        foreach ($this->options as $index => $option) {
            $type = $option['headerGroup'] ?? '';
            $finalLocalOptions[] = [
                'id' => 'local_'.$index,
                'type' => $type,
                'headerGroup' => $this->headerLabel ?? SelectOptionService::header($type),
                'options' => SelectOptionService::grouped($option['options'] ?? [], $type),
            ];
        }

        return $finalLocalOptions;
    }

    /**
     * Get the view / contents that represent the component.
     */
    public function render(): View
    {
        return view('components.select-box');
    }
}
