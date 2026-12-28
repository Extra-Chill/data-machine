/**
 * Recipe Schema Block - Editor Interface
 *
 * React-based Gutenberg block editor interface for Schema.org Recipe data
 * with comprehensive field groups and validation
 */

const { registerBlockType } = wp.blocks;
const { InspectorControls, MediaUpload, MediaUploadCheck } = wp.blockEditor;
const { 
    PanelBody, 
    TextControl, 
    TextareaControl, 
    Button, 
    SelectControl, 
    Notice,
} = wp.components;
const { useState } = wp.element;
const { __, _n, sprintf } = wp.i18n;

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
const ArrayInput = ({ label, items, onChange, placeholder }) => {
    const addItem = () => {
        onChange([...items, '']);
    };
    
    const updateItem = (index, value) => {
        const newItems = [...items];
        newItems[index] = value;
        onChange(newItems);
    };
    
    const removeItem = (index) => {
        const newItems = items.filter((_, i) => i !== index);
        onChange(newItems);
    };
    
    return (
        <div className="recipe-array-input" role="group" aria-label={label}>
            <span className="recipe-field-label">{label}</span>
            {items.map((item, index) => (
                <div key={index} style={{ display: 'flex', gap: '10px', marginBottom: '10px' }}>
                    <TextareaControl
                        value={item}
                        onChange={(value) => updateItem(index, value)}
                        placeholder={placeholder}
                        rows={2}
                    />
                    <Button
                        isSecondary
                        isDestructive
                        onClick={() => removeItem(index)}
                    >
                        {__('Remove', 'datamachine-recipes')}
                    </Button>
                </div>
            ))}
            <Button isPrimary onClick={addItem}>
                {__('Add Item', 'datamachine-recipes')}
            </Button>
        </div>
    );
};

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
    
    const removeTag = (indexToRemove) => {
        onChange(tags.filter((_, index) => index !== indexToRemove));
    };
    
    const handleKeyPress = (e) => {
        if (e.key === 'Enter') {
            e.preventDefault();
            addTag();
        }
    };
    
    return (
        <div className="recipe-tag-input" role="group" aria-label={label}>
            <span className="recipe-field-label">{label}</span>
            <div style={{ marginBottom: '10px' }}>
                {tags.map((tag, index) => (
                    <span key={index} className="recipe-tag" style={{ 
                        display: 'inline-block', 
                        background: '#e0e0e0', 
                        padding: '2px 8px', 
                        margin: '2px', 
                        borderRadius: '3px' 
                    }}>
                        {tag}
                        <button 
                            onClick={() => removeTag(index)}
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
                    onKeyPress={handleKeyPress}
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
 */
registerBlockType('datamachine-recipes/recipe-schema', {
    title: __('Recipe Schema', 'datamachine-recipes'),
    icon: 'food',
    category: 'common',
    description: __('Complete Schema.org Recipe structured data block', 'datamachine-recipes'),
    
    edit: ({ attributes, setAttributes }) => {
        const {
            recipeName,
            description,
            images,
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
        
        // Cuisine options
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
            <>
                <InspectorControls>
                    {/* Basic Information */}
                    <PanelBody title={__('Basic Information', 'datamachine-recipes')} initialOpen={true}>
                        <TextControl
                            label={__('Recipe Name', 'datamachine-recipes')}
                            value={recipeName}
                            onChange={(value) => setAttributes({ recipeName: value })}
                        />
                        
                        <TextareaControl
                            label={__('Description', 'datamachine-recipes')}
                            value={description}
                            onChange={(value) => setAttributes({ description: value })}
                            rows={4}
                        />
                        
                        <MediaUploadCheck>
                            <MediaUpload
                                onSelect={(media) => {
                                    const newImages = Array.isArray(media) ? media : [media];
                                    setAttributes({ 
                                        images: newImages.map(img => ({
                                            id: img.id,
                                            url: img.url,
                                            alt: img.alt || img.title
                                        }))
                                    });
                                }}
                                allowedTypes={['image']}
                                multiple={true}
                                value={images.map(img => img.id)}
                                render={({ open }) => (
                                    <Button isPrimary onClick={open}>
                                        {images.length > 0 
                                            ? __('Change Images', 'datamachine-recipes')
                                            : __('Add Images', 'datamachine-recipes')
                                        }
                                    </Button>
                                )}
                            />
                        </MediaUploadCheck>
                        
                        {images.length > 0 && (
                            <div style={{ marginTop: '10px' }}>
                                {images.map((image, index) => (
                                    <img key={index} src={image.url} alt={image.alt} 
                                         style={{ width: '100px', height: '100px', objectFit: 'cover', margin: '5px' }} />
                                ))}
                            </div>
                        )}
                    </PanelBody>
                    
                    {/* Timing */}
                    <PanelBody title={__('Timing', 'datamachine-recipes')} initialOpen={false}>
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
                            placeholder="e.g., 4 servings, 12 cookies"
                        />
                    </PanelBody>
                    
                    {/* Categories & Cuisine */}
                    <PanelBody title={__('Categories & Cuisine', 'datamachine-recipes')} initialOpen={false}>
                        <TagInput
                            label={__('Recipe Categories', 'datamachine-recipes')}
                            tags={recipeCategory}
                            onChange={(value) => setAttributes({ recipeCategory: value })}
                        />
                        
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
                            placeholder="e.g., Baking, Frying, Grilling"
                        />
                    </PanelBody>
                    
                    {/* Ingredients */}
                    <PanelBody title={__('Ingredients', 'datamachine-recipes')} initialOpen={false}>
                        <ArrayInput
                            label={__('Recipe Ingredients', 'datamachine-recipes')}
                            items={recipeIngredient}
                            onChange={(value) => setAttributes({ recipeIngredient: value })}
                            placeholder="e.g., 1 cup flour, 2 eggs, 1/2 cup sugar"
                        />
                    </PanelBody>
                    
                    {/* Instructions */}
                    <PanelBody title={__('Instructions', 'datamachine-recipes')} initialOpen={false}>
                        <ArrayInput
                            label={__('Recipe Instructions', 'datamachine-recipes')}
                            items={recipeInstructions}
                            onChange={(value) => setAttributes({ recipeInstructions: value })}
                            placeholder="Enter each step of the recipe"
                        />
                    </PanelBody>
                    
                    {/* Nutrition */}
                    <PanelBody title={__('Nutrition Information', 'datamachine-recipes')} initialOpen={false}>
                        <TextControl
                            label={__('Calories', 'datamachine-recipes')}
                            value={nutrition.calories || ''}
                            onChange={(value) => setAttributes({ 
                                nutrition: { ...nutrition, calories: value } 
                            })}
                            placeholder="e.g., 250 calories"
                        />
                        
                        <TextControl
                            label={__('Carbohydrates', 'datamachine-recipes')}
                            value={nutrition.carbohydrateContent || ''}
                            onChange={(value) => setAttributes({ 
                                nutrition: { ...nutrition, carbohydrateContent: value } 
                            })}
                            placeholder="e.g., 30g"
                        />
                        
                        <TextControl
                            label={__('Protein', 'datamachine-recipes')}
                            value={nutrition.proteinContent || ''}
                            onChange={(value) => setAttributes({ 
                                nutrition: { ...nutrition, proteinContent: value } 
                            })}
                            placeholder="e.g., 15g"
                        />
                        
                        <TextControl
                            label={__('Fat', 'datamachine-recipes')}
                            value={nutrition.fatContent || ''}
                            onChange={(value) => setAttributes({ 
                                nutrition: { ...nutrition, fatContent: value } 
                            })}
                            placeholder="e.g., 10g"
                        />
                        
                        <TextControl
                            label={__('Serving Size', 'datamachine-recipes')}
                            value={nutrition.servingSize || ''}
                            onChange={(value) => setAttributes({ 
                                nutrition: { ...nutrition, servingSize: value } 
                            })}
                            placeholder="e.g., 1 cup"
                        />
                    </PanelBody>
                    
                    {/* Additional Information */}
                    <PanelBody title={__('Additional Information', 'datamachine-recipes')} initialOpen={false}>
                        <TagInput
                            label={__('Keywords/Tags', 'datamachine-recipes')}
                            tags={keywords}
                            onChange={(value) => setAttributes({ keywords: value })}
                        />
                        
                        <TagInput
                            label={__('Suitable for Diet', 'datamachine-recipes')}
                            tags={suitableForDiet}
                            onChange={(value) => setAttributes({ suitableForDiet: value })}
                        />
                        
                        <TextControl
                            label={__('Estimated Cost', 'datamachine-recipes')}
                            value={estimatedCost}
                            onChange={(value) => setAttributes({ estimatedCost: value })}
                            placeholder="e.g., $15, £10"
                        />
                        
                        <ArrayInput
                            label={__('Tools/Equipment', 'datamachine-recipes')}
                            items={tool}
                            onChange={(value) => setAttributes({ tool: value })}
                            placeholder="e.g., mixing bowl, whisk, oven"
                        />
                    </PanelBody>
                </InspectorControls>
                
                {/* Block Content in Editor */}
                <div className="recipe-schema-block-editor">
                    <h3>{__('Recipe Schema Block', 'datamachine-recipes')}</h3>
                    
                    {recipeName ? (
                        <h4>{recipeName}</h4>
                    ) : (
                        <p style={{ color: '#888' }}>
                            {__('Configure your recipe in the sidebar panel →', 'datamachine-recipes')}
                        </p>
                    )}
                    
                    {description && (
                        <p>{description}</p>
                    )}
                    
                    {recipeIngredient.length > 0 && (
                        <div>
                            <strong>{__('Ingredients:', 'datamachine-recipes')}</strong>
                            <ul>
                                {recipeIngredient.slice(0, 3).map((ingredient, index) => (
                                    <li key={index}>{ingredient}</li>
                                ))}
                                {recipeIngredient.length > 3 && (
                                    <li>
                                        <em>
                                            {sprintf(
                                                /* translators: %d: Number of additional ingredients. */
                                                _n('+ %d more ingredient', '+ %d more ingredients', recipeIngredient.length - 3, 'datamachine-recipes'),
                                                recipeIngredient.length - 3
                                            )}
                                        </em>
                                    </li>
                                )}
                            </ul>
                        </div>
                    )}
                    
                    {recipeInstructions.length > 0 && (
                        <div>
                            <strong>{__('Instructions:', 'datamachine-recipes')}</strong>
                            <ol>
                                {recipeInstructions.slice(0, 2).map((instruction, index) => (
                                    <li key={index}>{instruction.substring(0, 100)}...</li>
                                ))}
                                {recipeInstructions.length > 2 && (
                                    <li>
                                        <em>
                                            {sprintf(
                                                /* translators: %d: Number of additional steps. */
                                                _n('+ %d more step', '+ %d more steps', recipeInstructions.length - 2, 'datamachine-recipes'),
                                                recipeInstructions.length - 2
                                            )}
                                        </em>
                                    </li>
                                )}
                            </ol>
                        </div>
                    )}
                    
                    <Notice status="info" isDismissible={false}>
                        {__('This block will generate complete Schema.org structured data for your recipe.', 'datamachine-recipes')}
                    </Notice>
                </div>
            </>
        );
    },
    
    save: () => {
        // Block rendering is handled by PHP
        return null;
    }
});