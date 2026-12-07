<div class="relative w-full min-w-0 overflow-hidden {{ $heightClass }}">
    <canvas id="{{ $resolvedChartId }}" class="max-w-full"></canvas>
</div>

@push('footer')
    <script>
        document.addEventListener("DOMContentLoaded", () => {
            const chartId = @json($resolvedChartId);
            const canvas = document.getElementById(chartId);
            if (!canvas || typeof Chart === 'undefined') return;

            const ctx = canvas.getContext('2d');
            const getTheme = () => window.getFreeAmirChartTheme ? window.getFreeAmirChartTheme() : {
                textColor: '#475569',
                mutedTextColor: '#64748b',
                gridColor: 'rgba(148, 163, 184, 0.24)',
                tooltipBackgroundColor: '#111827',
                tooltipTextColor: '#f8fafc',
            };

            window.__chartInstances = window.__chartInstances || {};
            if (window.__chartInstances[chartId]) {
                window.__chartInstances[chartId].destroy();
            }

            window.__chartInstances[chartId] = new Chart(ctx, {
                type: 'bar',
                data: {
                    labels: @json($labels),
                    datasets: @json($normalizedDatasets).map((dataset) => ({
                        ...dataset,
                        backgroundColor: (context) => {
                            const value = context.raw ?? 0;
                            const positive = dataset.backgroundColor ||
                                @json($backgroundColor);
                            const negative = dataset.negativeColor ||
                                @json($negativeColor);
                            return value >= 0 ? positive : negative;
                        },
                        borderColor: (context) => {
                            const value = context.raw ?? 0;
                            const positive = dataset.borderColor ||
                                @json($borderColor);
                            const negative = dataset.negativeBorderColor || dataset
                                .negativeColor || @json($negativeColor);
                            return value >= 0 ? positive : negative;
                        },
                    }))
                },
                options: {
                    responsive: true,
                    maintainAspectRatio: false,
                    onClick: (event, elements, chart) => {
                        const links = @json($links);
                        if (!links.length) return;
                        const points = chart.getElementsAtEventForMode(event, 'index', { intersect: true }, true);
                        const index = points[0]?.index;
                        if (index !== undefined && links[index]) window.location.href = links[index];
                    },
                    onHover: (event, elements, chart) => {
                        if (!@json(! empty($links))) return;
                        const points = chart.getElementsAtEventForMode(event, 'index', { intersect: true }, true);
                        event.native.target.style.cursor = points.length ? 'pointer' : 'default';
                    },
                    scales: {
                        x: {
                            grid: {
                                color: () => getTheme().gridColor,
                            },
                            ticks: {
                                color: () => getTheme().mutedTextColor,
                                font: {
                                    size: 11
                                }
                            }
                        },
                        y: {
                            beginAtZero: true,
                            grid: {
                                color: () => getTheme().gridColor,
                            },
                            ticks: {
                                color: () => getTheme().mutedTextColor,
                                display: false
                            }
                        }
                    },
                    plugins: {
                        legend: {
                            display: @json($resolvedShowLegend),
                            labels: {
                                color: () => getTheme().textColor,
                            },
                        },
                        tooltip: {
                            rtl: true,
                            backgroundColor: () => getTheme().tooltipBackgroundColor,
                            titleColor: () => getTheme().tooltipTextColor,
                            bodyColor: () => getTheme().tooltipTextColor,
                            titleFont: {
                                size: 12
                            },
                            bodyFont: {
                                size: 12
                            },
                            padding: 10,
                            callbacks: {
                                label: (ctx) =>
                                    `${ctx.dataset.label ? ctx.dataset.label + ': ' : ''}${ctx.raw.toLocaleString()}`,
                                footer: ([point]) => (@json($linkLabels))[point?.dataIndex] ?? '',
                            }
                        },
                        datalabels: {
                            anchor: 'end',
                            align: 'top',
                            color: (context) => context.dataset.datalabelColor || @json($datalabelColor),
                            font: {
                                weight: 'bold',
                                size: 12
                            },
                            formatter: (value) => value.toLocaleString()
                        }
                    }
                }
            });

            window.addEventListener('theme:changed', () => {
                window.__chartInstances[chartId]?.update();
            });
        });
    </script>
@endpush
