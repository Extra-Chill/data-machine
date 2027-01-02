(function(blocks,blockEditor,components,element){
    var createElement=element.createElement,RichText=blockEditor.RichText,InspectorControls=blockEditor.InspectorControls;
    var attributes=__BLOCK_ATTRIBUTES__;
/* __ESCAPE_ATTRIBUTE__ */
__CONTROL_HELPERS__
/* __STYLE_OBJECT__ */
    function optionMarkup(options){
        var output='',group=0;
        (options||[]).forEach(function(option){
            if(!option||(!Object.prototype.hasOwnProperty.call(option,'initialSelected')&&!String(option.label||'').trim()))return;
            var next=option.group?option.group.index:0;
            if(next!==group){if(group)output+='</optgroup>';if(next)output+='<optgroup label="'+escapeAttribute(option.group.label)+'"'+(option.group.disabled?' disabled':'')+'>';group=next;}
            var value=Object.prototype.hasOwnProperty.call(option,'value')?option.value:option.label;
            output+='<option'+(option.valueDeclared===false?'':' value="'+escapeAttribute(value)+'"')+(option.selected?' selected':'')+(option.disabled?' disabled':'')+'>'+escapeAttribute(option.label)+'</option>';
        });
        return output+(group?'</optgroup>':'');
    }
    function markup(attrs){
        var output='<select';
        ['id','name','form','size','ariaLabel','ariaLabelledby','placeholder','className','style'].forEach(function(key){if(attrs[key])output+=' '+({className:'class',ariaLabel:'aria-label',ariaLabelledby:'aria-labelledby'}[key]||key)+'="'+escapeAttribute(attrs[key])+'"';});
        ['required','disabled','multiple'].forEach(function(key){if(attrs[key])output+=' '+key;});
        output+=dataMarkup(attrs)+controlState('select',attrs)+'>'+optionMarkup(attrs.options)+'</select>';
        return attrs.label?'<label'+(attrs.labelClassName?' class="'+escapeAttribute(attrs.labelClassName)+'"':'')+(attrs.labelStyle?' style="'+escapeAttribute(attrs.labelStyle)+'"':'')+'>'+(attrs.labelMarkup||escapeAttribute(attrs.label))+output+'</label>':output;
    }
    function optionText(options){return (options||[]).map(function(option){return String(option.value||'')+'|'+String(option.label||'')+(option.selected?'|selected':'')+(option.disabled?'|disabled':'');}).join('\n');}
    function parseOptions(value,previous){return String(value||'').split(/\n/).map(function(line,index){var parts=line.split('|');if(!parts[1])return null;var selected=parts[2]==='selected'||parts[3]==='selected';return Object.assign({},(previous||[])[index],{value:parts[0],valueDeclared:true,label:parts[1],selected:selected,initialSelected:selected,disabled:parts[2]==='disabled'||parts[3]==='disabled'});}).filter(Boolean);}
    function edit(props){
        var attrs=props.attributes;
        var selectProps={id:attrs.id||undefined,name:attrs.name||undefined,form:attrs.form||undefined,className:attrs.className||undefined,style:styleObject(attrs.style),multiple:attrs.multiple,disabled:attrs.disabled,required:attrs.required,
            dangerouslySetInnerHTML:{__html:optionMarkup(attrs.options)},ref:function(node){if(!node||!(attrs.options||[]).some(function(option){return Object.prototype.hasOwnProperty.call(option,'initialSelected');}))return;(attrs.options||[]).forEach(function(option,index){if(node.options[index])node.options[index].defaultSelected=!!option.selected;});node.selectedIndex=-1;(attrs.options||[]).forEach(function(option,index){if(node.options[index])node.options[index].selected=Object.prototype.hasOwnProperty.call(option,'initialSelected')?option.initialSelected:!!option.selected;});},
            onChange:function(event){var node=event.target;props.setAttributes({options:(attrs.options||[]).map(function(option,index){var selected=!!node.options[index].selected;return Object.assign({},option,{selected:selected,initialSelected:selected});})});}};
        var blockProps=blockEditor.useBlockProps(attrs.label?{className:attrs.labelClassName||undefined,style:styleObject(attrs.labelStyle)}:selectProps);
        var labelContent=attrs.labelMarkup?createElement(RichText,{tagName:'span',value:attrs.labelMarkup,allowedFormats:['core/bold','core/italic','core/strikethrough','core/underline'],onChange:function(labelMarkup){props.setAttributes( { labelMarkup: labelMarkup } );}}):attrs.label;
        var field=attrs.label?createElement('label',blockProps,labelContent,createElement('select',selectProps)):createElement('select',blockProps);
        return createElement(element.Fragment,null,createElement(InspectorControls,null,createElement(components.PanelBody,{title:'Select settings'},
            createElement(components.TextControl,{label:'Label',value:attrs.label||'',onChange:function(label){props.setAttributes( { label: label } );}}),
            createElement(components.TextControl,{label:'Field name',value:attrs.name||'',onChange:function(name){props.setAttributes({name:name});}}),
            createElement(components.TextControl,{label:'Placeholder',value:attrs.placeholder||'',onChange:function(placeholder){props.setAttributes({placeholder:placeholder});}}),
            createElement(components.TextareaControl,{label:'Options',help:'One per line: value|label|selected|disabled',value:optionText(attrs.options),onChange:function(value){props.setAttributes({options:parseOptions(value,attrs.options)});}}))),field);
    }
    function save(props){return createElement(element.RawHTML,null,markup(props.attributes));}
    blocks.registerBlockType('__BLOCK_NAME__',{attributes:attributes,supports:{html:false},edit:edit,save:save});
})(window.wp.blocks,window.wp.blockEditor,window.wp.components,window.wp.element);
