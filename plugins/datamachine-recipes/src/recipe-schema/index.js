/**
 * Recipe Schema Block - Gutenberg Editor Interface
 *
 * React-based Gutenberg block editor providing comprehensive Schema.org Recipe data input.
 * Features specialized components for duration input, array management, and tag handling.
 * Generates structured data attributes for server-side Schema.org markup rendering.
 *
 * @package
 * @since 1.0.0
 */

/**
 * WordPress dependencies
 */
import { registerBlockType } from '@wordpress/blocks';
import { useBlockProps } from '@wordpress/block-editor';
import { 
    TextControl, 
    TextareaControl, 
    Button, 
    SelectControl, 
} from '@wordpress/components';
import { useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';

/**
 * Edit an ISO 8601 recipe duration using separate hour and minute fields.
 *
 * @param {Object}   props          Component props.
 * @param {string}   props.label    Field group label.
 * @param {string}   props.value    Current duration (e.g. "PT30M").
 * @param {Function} props.onChange Receives the new duration after an edit.
 */
const DurationInput = ({ label, value, onChange }) => {
    const duration = value?.startsWith('PT') ? value.slice(2) : '';
    const hours = Number(duration.match(/(\d+)H/)?.[1] ?? 0);
    const minutes = Number(duration.match(/(\d+)M/)?.[1] ?? 0);

    const updateDuration = (nextHours, nextMinutes) => {
        if (nextHours === hours && nextMinutes === minutes) {
            return;
        }

        const hourPart = nextHours > 0 ? `${nextHours}H` : '';
        const minutePart = nextMinutes > 0 ? `${nextMinutes}M` : '';
        onChange(hourPart || minutePart ? `PT${hourPart}${minutePart}` : '');
    };

    return (
        <div className="recipe-duration-input" role="group" aria-label={label}>
            <span className="recipe-field-label">{label}</span>
            <div style={{ display: 'flex', gap: '10px', alignItems: 'center' }}>
                <TextControl
                    type="number"
                    label={__('Hours', 'datamachine-recipes')}
                    value={hours}
                    min={0}
                    onChange={(input) => updateDuration(Math.max(0, parseInt(input, 10) || 0), minutes)}
                />
                <TextControl
                    type="number"
                    label={__('Minutes', 'datamachine-recipes')}
                    value={minutes}
                    min={0}
                    max={59}
                    onChange={(input) => updateDuration(hours, Math.min(59, Math.max(0, parseInt(input, 10) || 0)))}
                />
            </div>
        </div>
    );
};

/**
 * Edit a list of items.
 *
 * @param {Object}   props             Component props.
 * @param {string}   props.label       Field group label.
 * @param {string[]} props.items       Current items.
 * @param {Function} props.onChange    Receives the updated items.
 * @param {string}   props.placeholder Placeholder for new items.
 */
const ArrayInput = ({ label, items, onChange, placeholder }) => (
    <div className="recipe-array-input" role="group" aria-label={label}>
        <span className="recipe-field-label">{label}</span>
        {items.map((item, index) => (
            <div key={index} style={{ display: 'flex', gap: '10px', marginBottom: '10px' }}>
                <TextareaControl
                    value={item}
                    onChange={(value) => {
                        const updateItem = (itemIndex, newValue) => {
                            const newItems = [...items];
                            newItems[itemIndex] = newValue;
                            onChange(newItems);
                        };
                        updateItem(index, value);
                    }}
                    placeholder={placeholder}
                    rows={2}
                />
                <Button
                    isSecondary
                    isDestructive
                    onClick={() => {
                        const removeItem = (itemIndex) => {
                            const newItems = items.filter((_, i) => i !== itemIndex);
                            onChange(newItems);
                        };
                        removeItem(index);
                    }}
                >
                    {__('Remove', 'datamachine-recipes')}
                </Button>
            </div>
        ))}
        <Button
            isPrimary
            onClick={() => {
                onChange([...items, '']);
            }}
        >
            {__('Add Item', 'datamachine-recipes')}
        </Button>
    </div>
);

/**
 * Edit a list of tags.
 *
 * @param {Object}   props          Component props.
 * @param {string}   props.label    Field group label.
 * @param {string[]} props.tags     Current tags.
 * @param {Function} props.onChange Receives the updated tags.
 */
const TagInput = ({ label, tags, onChange }) => {
    const [inputValue, setInputValue] = useState('');
    
    const addTag = () => {
        if (inputValue.trim() && !tags.includes(inputValue.trim())) {
            onChange([...tags, inputValue.trim()]);
            setInputValue('');
        }
    };
    
    return (
        <div className="recipe-tag-input" role="group" aria-label={label}>
            <span className="recipe-field-label">{label}</span>
            <div style={{ marginBottom: '10px' }}>
                {tags.map((tag, index) => (
                    <span 
                        key={index}
                        className="recipe-tag"
                        style={{ 
                            display: 'inline-block', 
                            background: '#e0e0e0', 
                            padding: '2px 8px', 
                            margin: '2px', 
                            borderRadius: '3px' 
                        }}
                    >
                        {tag}
                        <button
                            onClick={() => {
                                const removeTag = (tagIndex) => {
                                    onChange(tags.filter((_, i) => i !== tagIndex));
                                };
                                removeTag(index);
                            }}
                            style={{ marginLeft: '5px', background: 'none', border: 'none', cursor: 'pointer' }}
                        >
                            ×
                        </button>
                    </span>
                ))}
            </div>
            <div style={{ display: 'flex', gap: '10px' }}>
                <TextControl
                    value={inputValue}
                    onChange={setInputValue}
                    onKeyPress={(e) => {
                        if (e.key === 'Enter') {
                            e.preventDefault();
                            addTag();
                        }
                    }}
                    placeholder={__('Enter tag and press Enter', 'datamachine-recipes')}
                />
                <Button isSecondary onClick={addTag}>
                    {__('Add', 'datamachine-recipes')}
                </Button>
            </div>
        </div>
    );
};

/**
 * Register Recipe Schema Block
 *
 * Main block registration with comprehensive edit interface for Schema.org Recipe data.
 * Provides organized field groups (Basic Info, Timing, Categories, Nutrition, etc.)
 * and uses server-side rendering for Schema.org markup generation.
 */
registerBlockType('datamachine-recipes/recipe-schema', {
    title: __('Recipe Schema', 'datamachine-recipes'),
    icon: 'food',
    category: 'common',
    description: __('Complete Schema.org Recipe structured data block', 'datamachine-recipes'),
    
    edit: function RecipeEdit({ attributes, setAttributes }) {
        const {
            recipeName,
            description,
            prepTime,
            cookTime,
            totalTime,
            recipeYield,
            recipeCategory,
            recipeCuisine,
            recipeIngredient,
            recipeInstructions,
            nutrition,
            suitableForDiet,
            keywords,
            cookingMethod,
            estimatedCost,
            tool
        } = attributes;

        const blockProps = useBlockProps();
        
        const cuisineOptions = [
            { label: __('Select Cuisine', 'datamachine-recipes'), value: '' },
            { label: __('American', 'datamachine-recipes'), value: 'American' },
            { label: __('Italian', 'datamachine-recipes'), value: 'Italian' },
            { label: __('Mexican', 'datamachine-recipes'), value: 'Mexican' },
            { label: __('Chinese', 'datamachine-recipes'), value: 'Chinese' },
            { label: __('Indian', 'datamachine-recipes'), value: 'Indian' },
            { label: __('French', 'datamachine-recipes'), value: 'French' },
            { label: __('Mediterranean', 'datamachine-recipes'), value: 'Mediterranean' },
            { label: __('Asian', 'datamachine-recipes'), value: 'Asian' },
            { label: __('European', 'datamachine-recipes'), value: 'European' },
            { label: __('Other', 'datamachine-recipes'), value: 'Other' }
        ];
        
        return (
            <div {...blockProps}>
                <div style={{ 
                    background: '#f8f9fa', 
                    border: '1px solid #e0e0e0', 
                    borderRadius: '4px', 
                    padding: '16px', 
                    marginBottom: '20px' 
                }}>
                    <h3 style={{ margin: '0 0 8px 0', color: '#1e1e1e' }}>
                        🍽️ {__('Recipe Schema Block', 'datamachine-recipes')}
                    </h3>
                    <p style={{ margin: 0, color: '#666', fontSize: '14px' }}>
                        {__('This block generates structured data for search engines using the post featured image. Content is not displayed on the frontend but provides rich recipe information for SEO and search results.', 'datamachine-recipes')}
                    </p>
                </div>

                <div style={{ marginBottom: '24px' }}>
                    <h4 style={{ marginBottom: '12px', color: '#1e1e1e' }}>
                        {__('Basic Information', 'datamachine-recipes')}
                    </h4>
                    
                    <TextControl
                        label={__('Recipe Name', 'datamachine-recipes')}
                        value={recipeName}
                        onChange={(value) => setAttributes({ recipeName: value })}
                        style={{ marginBottom: '12px' }}
                    />
                    
                    <TextareaControl
                        label={__('Description', 'datamachine-recipes')}
                        value={description}
                        onChange={(value) => setAttributes({ description: value })}
                        rows={4}
                        style={{ marginBottom: '12px' }}
                    />
                    
                </div>

                <div style={{ marginBottom: '24px' }}>
                    <h4 style={{ marginBottom: '12px', color: '#1e1e1e' }}>
                        {__('Timing', 'datamachine-recipes')}
                    </h4>
                    
                    <div style={{ display: 'grid', gridTemplateColumns: 'repeat(auto-fit, minmax(200px, 1fr))', gap: '12px' }}>
                        <DurationInput
                            label={__('Prep Time', 'datamachine-recipes')}
                            value={prepTime}
                            onChange={(value) => setAttributes({ prepTime: value })}
                        />
                        
                        <DurationInput
                            label={__('Cook Time', 'datamachine-recipes')}
                            value={cookTime}
                            onChange={(value) => setAttributes({ cookTime: value })}
                        />
                        
                        <DurationInput
                            label={__('Total Time', 'datamachine-recipes')}
                            value={totalTime}
                            onChange={(value) => setAttributes({ totalTime: value })}
                        />
                        
                        <TextControl
                            label={__('Yield (servings)', 'datamachine-recipes')}
                            value={recipeYield}
                            onChange={(value) => setAttributes({ recipeYield: value })}
                            placeholder="e.g., 4 servings"
                        />
                    </div>
                </div>

                <div style={{ marginBottom: '24px' }}>
                    <h4 style={{ marginBottom: '12px', color: '#1e1e1e' }}>
                        {__('Categories & Cuisine', 'datamachine-recipes')}
                    </h4>
                    
                    <div style={{ display: 'grid', gridTemplateColumns: 'repeat(auto-fit, minmax(200px, 1fr))', gap: '12px' }}>
                        <SelectControl
                            label={__('Cuisine', 'datamachine-recipes')}
                            value={recipeCuisine}
                            options={cuisineOptions}
                            onChange={(value) => setAttributes({ recipeCuisine: value })}
                        />
                        
                        <TextControl
                            label={__('Cooking Method', 'datamachine-recipes')}
                            value={cookingMethod}
                            onChange={(value) => setAttributes({ cookingMethod: value })}
                            placeholder="e.g., Baking, Frying"
                        />
                    </div>
                    
                    <div style={{ marginTop: '12px' }}>
                        <TagInput
                            label={__('Recipe Categories', 'datamachine-recipes')}
                            tags={recipeCategory}
                            onChange={(value) => setAttributes({ recipeCategory: value })}
                        />
                    </div>
                </div>

                <div style={{ marginBottom: '24px' }}>
                    <ArrayInput
                        label={__('Recipe Ingredients', 'datamachine-recipes')}
                        items={recipeIngredient}
                        onChange={(value) => setAttributes({ recipeIngredient: value })}
                        placeholder="e.g., 1 cup flour, 2 eggs, 1/2 cup sugar"
                    />
                </div>

                <div style={{ marginBottom: '24px' }}>
                    <ArrayInput
                        label={__('Recipe Instructions', 'datamachine-recipes')}
                        items={recipeInstructions}
                        onChange={(value) => setAttributes({ recipeInstructions: value })}
                        placeholder="Enter each step of the recipe"
                    />
                </div>

                <div style={{ marginBottom: '24px' }}>
                    <h4 style={{ marginBottom: '12px', color: '#1e1e1e' }}>
                        {__('Nutrition Information (Optional)', 'datamachine-recipes')}
                    </h4>
                    
                    <div style={{ display: 'grid', gridTemplateColumns: 'repeat(auto-fit, minmax(150px, 1fr))', gap: '12px' }}>
                        <TextControl
                            label={__('Calories', 'datamachine-recipes')}
                            value={nutrition.calories || ''}
                            onChange={(value) => setAttributes({ nutrition: { ...nutrition, calories: value } })}
                            placeholder="250 calories"
                        />
                        
                        <TextControl
                            label={__('Carbs', 'datamachine-recipes')}
                            value={nutrition.carbohydrateContent || ''}
                            onChange={(value) => setAttributes({ nutrition: { ...nutrition, carbohydrateContent: value } })}
                            placeholder="30g"
                        />
                        
                        <TextControl
                            label={__('Protein', 'datamachine-recipes')}
                            value={nutrition.proteinContent || ''}
                            onChange={(value) => setAttributes({ nutrition: { ...nutrition, proteinContent: value } })}
                            placeholder="15g"
                        />
                        
                        <TextControl
                            label={__('Fat', 'datamachine-recipes')}
                            value={nutrition.fatContent || ''}
                            onChange={(value) => setAttributes({ nutrition: { ...nutrition, fatContent: value } })}
                            placeholder="10g"
                        />
                        
                        <TextControl
                            label={__('Serving Size', 'datamachine-recipes')}
                            value={nutrition.servingSize || ''}
                            onChange={(value) => setAttributes({ nutrition: { ...nutrition, servingSize: value } })}
                            placeholder="1 cup"
                        />
                    </div>
                </div>

                <div style={{ marginBottom: '24px' }}>
                    <h4 style={{ marginBottom: '12px', color: '#1e1e1e' }}>
                        {__('Additional Information (Optional)', 'datamachine-recipes')}
                    </h4>
                    
                    <div style={{ marginBottom: '12px' }}>
                        <TagInput
                            label={__('Keywords/Tags', 'datamachine-recipes')}
                            tags={keywords}
                            onChange={(value) => setAttributes({ keywords: value })}
                        />
                    </div>
                    
                    <div style={{ marginBottom: '12px' }}>
                        <TagInput
                            label={__('Suitable for Diet', 'datamachine-recipes')}
                            tags={suitableForDiet}
                            onChange={(value) => setAttributes({ suitableForDiet: value })}
                        />
                    </div>
                    
                    <div style={{ display: 'grid', gridTemplateColumns: '1fr 1fr', gap: '12px' }}>
                        <TextControl
                            label={__('Estimated Cost', 'datamachine-recipes')}
                            value={estimatedCost}
                            onChange={(value) => setAttributes({ estimatedCost: value })}
                            placeholder="$15, £10"
                        />
                    </div>
                    
                    <div style={{ marginTop: '12px' }}>
                        <ArrayInput
                            label={__('Tools/Equipment', 'datamachine-recipes')}
                            items={tool}
                            onChange={(value) => setAttributes({ tool: value })}
                            placeholder="e.g., mixing bowl, whisk, oven"
                        />
                    </div>
                </div>
            </div>
        );
    },
    
    save: () => null,
});