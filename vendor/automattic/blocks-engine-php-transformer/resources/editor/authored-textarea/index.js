(function(blocks,blockEditor,components,element){
    var createElement=element.createElement,RichText=blockEditor.RichText,InspectorControls=blockEditor.InspectorControls;
    var attributes=__BLOCK_ATTRIBUTES__;
/* __ESCAPE_ATTRIBUTE__ */
__CONTROL_HELPERS__
/* __STYLE_OBJECT__ */
    function markup(attrs){
        var output='<textarea';
        ['id','name','form','placeholder','ariaLabel','className','style','rows','cols','maxLength'].forEach(function(key){if(attrs[key])output+=' '+({className:'class',ariaLabel:'aria-label',maxLength:'maxlength'}[key]||key)+'="'+escapeAttribute(attrs[key])+'"';});
        ['required','disabled','readOnly'].forEach(function(key){if(attrs[key])output+=' '+(key==='readOnly'?'readonly':key);});
        var value=attrs.value||'';
        output+=dataMarkup(attrs)+controlState('textarea',attrs)+'>'+(value.startsWith('\n')?'\n':'')+escapeAttribute(value)+'</textarea>';
        return attrs.label?'<label'+(attrs.labelClassName?' class="'+escapeAttribute(attrs.labelClassName)+'"':'')+(attrs.labelStyle?' style="'+escapeAttribute(attrs.labelStyle)+'"':'')+'>'+(attrs.labelMarkup||escapeAttribute(attrs.label))+output+'</label>':output;
    }
    function edit(props){
        var attrs=props.attributes;
        function valueEdit(value){props.setAttributes({value:value,initialValue:value});}
        var textareaProps=Object.assign({id:attrs.id||undefined,name:attrs.name||undefined,form:attrs.form||undefined,value:initialValue(attrs),placeholder:attrs.placeholder||undefined,
            'aria-label':attrs.ariaLabel||undefined,className:attrs.className||undefined,style:styleObject(attrs.style),rows:attrs.rows||undefined,cols:attrs.cols||undefined,maxLength:attrs.maxLength||undefined,
            required:attrs.required,disabled:attrs.disabled,readOnly:attrs.readOnly,ref:function(node){if(node){node.defaultValue=attrs.value||'';node.value=initialValue(attrs);}},onChange:function(event){valueEdit(event.target.value);}},safeData(attrs));
        var blockProps=blockEditor.useBlockProps(attrs.label?{className:attrs.labelClassName||undefined,style:styleObject(attrs.labelStyle)}:textareaProps);
        var labelContent=attrs.labelMarkup?createElement(RichText,{tagName:'span',value:attrs.labelMarkup,allowedFormats:['core/bold','core/italic','core/strikethrough','core/underline'],onChange:function(labelMarkup){props.setAttributes( { labelMarkup: labelMarkup } );}}):attrs.label;
        var field=attrs.label?createElement('label',blockProps,labelContent,createElement('textarea',textareaProps)):createElement('textarea',blockProps);
        return createElement(element.Fragment,null,createElement(InspectorControls,null,createElement(components.PanelBody,{title:'Field settings'},
            createElement(components.TextControl,{label:'Label',value:attrs.label||'',onChange:function(label){props.setAttributes( { label: label } );}}),
            createElement(components.TextControl,{label:'Field name',value:attrs.name||'',onChange:function(name){props.setAttributes({name:name});}}),
            createElement(components.TextControl,{label:'Placeholder',value:attrs.placeholder||'',onChange:function(placeholder){props.setAttributes({placeholder:placeholder});}}),
            createElement(components.TextControl,{label:'Rows',value:attrs.rows||'',onChange:function(rows){props.setAttributes({rows:rows});}}),
            createElement(components.TextareaControl,{label:'Default value',value:attrs.value||'',onChange:valueEdit}),
            createElement(components.ToggleControl,{label:'Required',checked:!!attrs.required,onChange:function(required){props.setAttributes({required:required});}}),
            createElement(components.ToggleControl,{label:'Disabled',checked:!!attrs.disabled,onChange:function(disabled){props.setAttributes({disabled:disabled});}}))),field);
    }
    function save(props){return createElement(element.RawHTML,null,markup(props.attributes));}
    blocks.registerBlockType('__BLOCK_NAME__',{attributes:attributes,supports:{html:false},edit:edit,save:save});
})(window.wp.blocks,window.wp.blockEditor,window.wp.components,window.wp.element);
