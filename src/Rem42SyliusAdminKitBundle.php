<?php

declare(strict_types=1);

namespace Rem42\SyliusAdminKit;

use Rem42\SyliusAdminKit\Environment\Twig\EnvironmentExtension;
use Rem42\SyliusAdminKit\QuickFilter\QuickFilterProviderInterface;
use Rem42\SyliusAdminKit\Theme\ThemeResolver;
use Symfony\Component\AssetMapper\AssetMapperInterface;
use Symfony\Component\Config\Definition\Builder\NodeBuilder;
use Symfony\Component\Config\Definition\Builder\ScalarNodeDefinition;
use Symfony\Component\Config\Definition\Configurator\DefinitionConfigurator;
use Symfony\Component\Config\Definition\Processor;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Extension\ConfigurationExtensionInterface;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Bundle\AbstractBundle;

/**
 * @phpstan-type Config array{
 *     theme: ?string,
 *     themes: array<string, string>,
 *     quick_filter: array{enabled: bool},
 *     active_filters: array{enabled: bool},
 *     environment: array{
 *         enabled: bool,
 *         name: string,
 *         environments: array<string, array{label: ?string, color: string, foreground: string}>,
 *         strip: bool,
 *         navbar: bool,
 *         login: bool,
 *     },
 *     entity_filter_autocomplete: array{enabled: bool},
 *     tags: array{enabled: bool},
 * }
 */
final class Rem42SyliusAdminKitBundle extends AbstractBundle
{
    protected string $extensionAlias = 'rem42_sylius_admin_kit';

    public function getPath(): string
    {
        return \dirname(__DIR__);
    }

    public function configure(DefinitionConfigurator $definition): void
    {
        $root = $definition->rootNode()->children();

        $root->scalarNode('theme')
            ->defaultNull()
            ->info('Theme whose templates are used. null = auto: "shadcn" if SyliusShadcnAdminUiBundle is loaded, "bootstrap" otherwise.')
        ;

        $root->arrayNode('themes')
            ->info('Custom themes: name => templates directory holding the same files as templates/{shadcn,bootstrap}/.')
            ->useAttributeAsKey('name')
            ->scalarPrototype()->end()
            ->defaultValue([])
        ;

        $this->addFeature($root, 'quick_filter');
        $this->addFeature($root, 'active_filters', 'Bar listing the criteria that filter the grid, each removable on its own.');
        $this->addEnvironment($root);
        $this->addFeature($root, 'entity_filter_autocomplete');
        $this->addFeature($root, 'tags', 'TagsType form type: a list of strings typed as removable tags (Stimulus controller "admin-kit--tags").');
    }

    /**
     * Section of an opt-in feature, disabled by default. Returns its options, to add the ones it has besides "enabled".
     */
    private function addFeature(NodeBuilder $root, string $name, ?string $info = null): NodeBuilder
    {
        $feature = $root->arrayNode($name)->addDefaultsIfNotSet();

        if (null !== $info) {
            $feature->info($info);
        }

        $options = $feature->children();
        $options->booleanNode('enabled')->defaultFalse();

        return $options;
    }

    private function addEnvironment(NodeBuilder $root): void
    {
        $options = $this->addFeature($root, 'environment', 'Coloured strip on top of every admin page and badge in the navbar and on the login page.');

        $options->scalarNode('name')
            ->info('Current environment, e.g. "%env(default:kernel.environment:APP_STAGE)%".')
            ->defaultValue('%kernel.environment%')
        ;

        $environment = $options->arrayNode('environments')
            ->info('Environments that show the indicator. Any other one (e.g. "prod") shows nothing.')
            ->useAttributeAsKey('name')
            ->performNoDeepMerging()
            ->defaultValue([
                'dev' => ['label' => null, 'color' => 'oklch(55.3% 0.195 38.402)', 'foreground' => '#fff'],
                'test' => ['label' => null, 'color' => 'oklch(54.1% 0.281 293.009)', 'foreground' => '#fff'],
                'staging' => ['label' => null, 'color' => 'oklch(54.6% 0.245 262.881)', 'foreground' => '#fff'],
                'preprod' => ['label' => null, 'color' => 'oklch(54.6% 0.245 262.881)', 'foreground' => '#fff'],
            ])
            ->arrayPrototype()
            ->children()
        ;

        $environment->scalarNode('label')->defaultNull()->info('Defaults to the upper-cased environment name.');
        $this->addColor($environment, 'color')->isRequired()->cannotBeEmpty()->info('Any CSS color.');
        $this->addColor($environment, 'foreground')->defaultValue('#fff')->info('Text color on top of "color".');

        $options->booleanNode('strip')->defaultTrue();
        $options->booleanNode('navbar')->defaultTrue();
        $options->booleanNode('login')->defaultTrue();
    }

    /**
     * A CSS color, refused when it could escape the declaration it is printed in.
     */
    private function addColor(NodeBuilder $node, string $name): ScalarNodeDefinition
    {
        $color = $node->scalarNode($name);
        $color->validate()
            ->ifTrue(static fn (mixed $value): bool => \is_string($value) && 1 === preg_match(EnvironmentExtension::FORBIDDEN_COLOR_CHARACTERS, $value))
            ->thenInvalid('Invalid CSS color %s.')
        ;

        return $color;
    }

    public function prependExtension(ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        $config = $this->processConfiguration($builder);

        $kernelBundles = $this->kernelBundles($builder);
        $theme = ThemeResolver::resolve($config['theme'], $config['themes'], $kernelBundles);

        $builder->setParameter('rem42_sylius_admin_kit.theme', $theme->name);
        $builder->setParameter('rem42_sylius_admin_kit.template_prefix', $theme->templatePrefix);

        if ($config['tags']['enabled']) {
            $this->prependTags($container, $kernelBundles, $theme->templatePrefix);
        }

        if (!isset($kernelBundles['SyliusTwigHooksBundle'])) {
            return;
        }

        $hooks = [];

        if ($config['quick_filter']['enabled']) {
            $hooks['sylius_admin.common.index.content.grid'] = ['rem42_admin_kit_quick_filters' => [
                'template' => $theme->templatePrefix . '/quick_filter/tabs.html.twig',
                'priority' => 100,
            ]];
        }

        if ($config['active_filters']['enabled']) {
            $hooks = array_replace_recursive($hooks, $this->activeFiltersHooks($theme->templatePrefix, isset($kernelBundles['SyliusShadcnAdminUiBundle'])));
        }

        if ($config['environment']['enabled']) {
            $hooks = array_replace($hooks, $this->environmentHooks($config['environment'], $theme->templatePrefix));
        }

        if ([] !== $hooks) {
            $container->extension('sylius_twig_hooks', ['hooks' => $hooks], prepend: true);
        }
    }

    /**
     * shadcn-admin-ui exposes hooks inside its filters panel: the count goes in its trigger, the list below it, and the
     * panel stays collapsed on load since the list shows the criteria. Other admin UIs get a bar above their panel.
     *
     * @return array<string, array<string, array<string, mixed>>>
     */
    private function activeFiltersHooks(string $templatePrefix, bool $shadcnAdminUi): array
    {
        $template = $templatePrefix . '/active_filters/%s.html.twig';
        $hookable = 'rem42_admin_kit_active_filters';

        if (!$shadcnAdminUi) {
            return ['sylius_admin.common.index.content.grid' => [$hookable => [
                'template' => \sprintf($template, 'bar'),
                'priority' => 50,
            ]]];
        }

        return [
            // Only the configuration: the template of the panel stays the one of shadcn-admin-ui.
            'sylius_admin.common.index.content.grid' => ['filters' => [
                'configuration' => ['open' => false, 'indicator' => false],
            ]],
            'sylius_admin.common.index.content.grid.filters#trigger' => [$hookable => ['template' => \sprintf($template, 'count')]],
            'sylius_admin.common.index.content.grid.filters#summary' => [$hookable => ['template' => \sprintf($template, 'summary')]],
        ];
    }

    /**
     * @param array{strip: bool, navbar: bool, login: bool} $config
     *
     * @return array<string, array<string, array<string, mixed>>>
     */
    private function environmentHooks(array $config, string $templatePrefix): array
    {
        $template = $templatePrefix . '/environment/%s.html.twig';
        $hookable = 'rem42_admin_kit_environment';
        $hooks = [];

        if ($config['strip']) {
            $hooks['sylius_admin.base#stylesheets'] = [$hookable => ['template' => \sprintf($template, 'strip')]];
        }

        if ($config['navbar']) {
            $hooks['sylius_admin.common.component.navbar.menu'] = [$hookable => [
                'template' => \sprintf($template, 'badge'),
                'priority' => 100,
                'configuration' => ['placement' => 'navbar'],
            ]];
        }

        if ($config['login']) {
            $hooks['sylius_admin.security.login.page'] = [$hookable => [
                'template' => \sprintf($template, 'badge'),
                'priority' => 1000,
                'configuration' => ['placement' => 'login'],
            ]];
        }

        return $hooks;
    }

    /**
     * The form theme of the tags widget, and its Stimulus controller next to the application ones (identifier
     * "admin-kit--tags", from its sub-directory), the way sylius/shadcn-admin-ui exposes its controllers.
     *
     * @param array<string, mixed> $kernelBundles
     */
    private function prependTags(ContainerConfigurator $container, array $kernelBundles, string $templatePrefix): void
    {
        if (isset($kernelBundles['TwigBundle'])) {
            $container->extension('twig', ['form_themes' => [$templatePrefix . '/tags/form_theme.html.twig']], prepend: true);
        }

        // Without StimulusBundle, loadExtension() fails with an explicit message: prepend nothing that could not load.
        if (!interface_exists(AssetMapperInterface::class) || !isset($kernelBundles['FrameworkBundle'], $kernelBundles['StimulusBundle'])) {
            return;
        }

        $container->extension('framework', [
            'asset_mapper' => ['paths' => [$this->getPath() . '/assets' => '@rem42/sylius-admin-kit']],
        ], prepend: true);
        $container->extension('stimulus', [
            'controller_paths' => ['%kernel.project_dir%/assets/controllers', $this->getPath() . '/assets/controllers'],
        ], prepend: true);
    }

    /**
     * @param Config $config
     */
    public function loadExtension(array $config, ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        $kernelBundles = $this->kernelBundles($builder);

        if ($config['quick_filter']['enabled'] || $config['active_filters']['enabled']) {
            $container->import('../config/services/grid.php');
        }

        if ($config['quick_filter']['enabled']) {
            $container->import('../config/services/quick_filter.php');
            $builder->registerForAutoconfiguration(QuickFilterProviderInterface::class)
                ->addTag('rem42_sylius_admin_kit.quick_filter_provider')
            ;
        }

        if ($config['active_filters']['enabled']) {
            $container->import('../config/services/active_filters.php');
        }

        if ($config['entity_filter_autocomplete']['enabled']) {
            if (!isset($kernelBundles['AutocompleteBundle'])) {
                throw new \LogicException('The "entity_filter_autocomplete" feature of rem42_sylius_admin_kit requires symfony/ux-autocomplete: install it and enable its AutocompleteBundle.');
            }

            $container->import('../config/services/entity_filter.php');
        }

        if ($config['tags']['enabled']) {
            if (!isset($kernelBundles['StimulusBundle'])) {
                throw new \LogicException('The "tags" feature of rem42_sylius_admin_kit requires symfony/stimulus-bundle: install it and enable its StimulusBundle.');
            }

            $container->import('../config/services/tags.php');
        }

        if ($config['environment']['enabled']) {
            $container->import('../config/services/environment.php');
            $container->services()->get('rem42_sylius_admin_kit.twig.extension.environment')
                ->arg('$name', $config['environment']['name'])
                ->arg('$environments', $config['environment']['environments'])
            ;
        }
    }

    /**
     * @return array<string, mixed> the "kernel.bundles" parameter: bundle name => class
     */
    private function kernelBundles(ContainerBuilder $builder): array
    {
        /** @var array<string, mixed> */
        return $builder->getParameter('kernel.bundles');
    }

    /**
     * The configuration of the bundle while prepending, which Symfony only gives to loadExtension().
     *
     * @return Config
     */
    private function processConfiguration(ContainerBuilder $builder): array
    {
        $extension = $this->getContainerExtension();

        if (!$extension instanceof ConfigurationExtensionInterface) {
            throw new \LogicException('The bundle extension must provide a configuration.');
        }

        // Prepending happens before parameters are resolved: do it here so that e.g. "enabled: '%app.flag%'" works.
        /** @var list<array<string, mixed>> $configs */
        $configs = $builder->getParameterBag()->resolveValue($builder->getExtensionConfig($extension->getAlias()));
        $configuration = $extension->getConfiguration($configs, $builder);

        if (null === $configuration) {
            throw new \LogicException('The bundle extension must provide a configuration.');
        }

        /** @var Config */
        return (new Processor())->processConfiguration($configuration, $configs);
    }
}
