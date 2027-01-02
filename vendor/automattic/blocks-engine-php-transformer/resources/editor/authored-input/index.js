(function(blocks,blockEditor,components,element){
    var createElement=element.createElement,RichText=blockEditor.RichText,InspectorControls=blockEditor.InspectorControls;
    var attributes=__BLOCK_ATTRIBUTES__;
/* __ESCAPE_ATTRIBUTE__ */
__CONTROL_HELPERS__
/* __STYLE_OBJECT__ */
    var indicatorPolicy=__INDICATOR_POLICY__;
    function indicatorTag(attrs){return ['progress','meter','output'].includes(attrs.tagName)?attrs.tagName:'';}
    function indicatorAttributes(attrs){
        var safe={},pattern=new RegExp(indicatorPolicy.pattern);
        Object.keys(attrs.indicatorAttributes||{}).sort().forEach(function(name){
            var value=attrs.indicatorAttributes[name];
            if(typeof value==='string'&&indicatorPolicy.excludedNames.indexOf(name)===-1&&name.indexOf(indicatorPolicy.excludedPrefix)!==0&&(indicatorPolicy.names.includes(name)||pattern.test(name)))safe[name]=value;
        });
        return safe;
    }
    function markup(attrs){
        var tag=indicatorTag(attrs);
        if(tag){
            var output='<'+tag;
            ['id','value','ariaLabel','className','style','min','max','low','high','optimum'].forEach(function(key){if(attrs[key]!==undefined&&attrs[key]!=='')output+=' '+({className:'class',ariaLabel:'aria-label'}[key]||key)+'="'+escapeAttribute(attrs[key])+'"';});
            var source=indicatorAttributes(attrs);
            Object.keys(source).forEach(function(name){output+=' '+name+'="'+escapeAttribute(source[name])+'"';});
            return output+'>'+escapeAttribute(attrs.fallbackText)+'</'+tag+'>';
        }
        var output='<input';
        ['type','id','name','form','value','placeholder','ariaLabel','className','style','min','max','step','size','src','alt','width','height','title'].forEach(function(key){
            if(key==='value'&&attrs.type==='file')return;
            if(attrs[key]||(key==='value'&&attrs.valueDeclared))output+=' '+({className:'class',ariaLabel:'aria-label'}[key]||key)+'="'+escapeAttribute(attrs[key])+'"';
        });
        output+=dataMarkup(attrs);
        ['required','disabled','readOnly','checked'].forEach(function(key){if(attrs[key])output+=' '+(key==='readOnly'?'readonly':key);});
        output+=controlState('input',attrs)+'>';
        if(!attrs.label)return output;
        var label=attrs.labelMarkup||escapeAttribute(attrs.label);
        return '<label'+(attrs.labelId?' id="'+escapeAttribute(attrs.labelId)+'"':'')+(attrs.labelClassName?' class="'+escapeAttribute(attrs.labelClassName)+'"':'')+(attrs.labelStyle?' style="'+escapeAttribute(attrs.labelStyle)+'"':'')+'>'+(attrs.labelAfterControl?output+label:label+output)+'</label>';
    }
    function edit(props){
        var attrs=props.attributes;
        function valueEdit(value){props.setAttributes({value:value,initialValue:value,valueDeclared:true});}
        // The block editor counts these types as no text field, so with the field
        // as the block itself, Backspace would delete the block, not a character.
        function keepTypingInField(event){if(['email','number','time'].includes(attrs.type)&&['Backspace','Delete'].includes(event.key))event.stopImmediatePropagation();}
        function checkedEdit(checked){props.setAttributes({checked:checked,initialChecked:checked,indeterminate:false});if(checked&&attrs.type==='radio')clearRadioPeers();}
        function radioOwner(clientId,blockAttrs){
            if(blockAttrs.form)return 'id:'+blockAttrs.form;
            var store=window.wp.data.select('core/block-editor'),parents=store.getBlockParents(clientId)||[];
            for(var index=parents.length-1;index>=0;index--){
                if(!/\/authored-native-form$/.test(store.getBlockName(parents[index])||''))continue;
                var form=store.getBlockAttributes(parents[index])||{};
                return form.id?'id:'+form.id:'block:'+parents[index];
            }
            return 'document';
        }
        function clearRadioPeers(){
            // A radio group has one checked control per form owner; the edited one wins.
            if(!attrs.name||!props.clientId||!window.wp.data)return;
            var store=window.wp.data.select('core/block-editor'),owner=radioOwner(props.clientId,attrs);
            store.getClientIdsWithDescendants().forEach(function(clientId){
                if(clientId===props.clientId||store.getBlockName(clientId)!=='__BLOCK_NAME__')return;
                var peer=store.getBlockAttributes(clientId)||{};
                if(peer.type!=='radio'||peer.name!==attrs.name||!(peer.checked||initialChecked(peer))||radioOwner(clientId,peer)!==owner)return;
                window.wp.data.dispatch('core/block-editor').updateBlockAttributes(clientId,{checked:false,initialChecked:false,indeterminate:false});
            });
        }
        var tag=indicatorTag(attrs);
        if(tag)return createElement(element.Fragment,null,
            createElement(InspectorControls,null,createElement(components.PanelBody,{title:'Indicator settings'},
                ...['value','min','max','low','high','optimum','fallbackText'].map(function(key){return createElement(components.TextControl,{label:key,value:attrs[key]||'',onChange:function(value){var update={};update[key]=value;props.setAttributes(update);}});}))),
            createElement(tag,blockEditor.useBlockProps(Object.assign(indicatorAttributes(attrs),{id:attrs.id||undefined,className:attrs.className||undefined,style:styleObject(attrs.style),value:attrs.value===''?undefined:attrs.value,min:attrs.min||undefined,max:attrs.max||undefined,low:attrs.low||undefined,high:attrs.high||undefined,optimum:attrs.optimum||undefined,'aria-label':attrs.ariaLabel||undefined})),attrs.fallbackText));
        var inputProps=Object.assign({type:attrs.type||'text',id:attrs.id||undefined,name:attrs.name||undefined,form:attrs.form||undefined,
            value:attrs.type==='file'?undefined:initialValue(attrs),checked:initialChecked(attrs),placeholder:attrs.placeholder||undefined,'aria-label':attrs.ariaLabel||undefined,
            className:attrs.className||undefined,style:styleObject(attrs.style),min:attrs.min||undefined,max:attrs.max||undefined,step:attrs.step||undefined,size:attrs.size||undefined,
            required:attrs.required,disabled:attrs.disabled,readOnly:attrs.readOnly,
            ref:function(node){if(node){node.onkeydown=keepTypingInField;if(attrs.type!=='file'){if(!attrs.valueDeclared&&!attrs.value)node.removeAttribute('value');else node.defaultValue=attrs.value||'';if(node.value!==initialValue(attrs))node.value=initialValue(attrs);}node.defaultChecked=!!attrs.checked;node.checked=initialChecked(attrs);node.indeterminate=!!attrs.indeterminate;}},
            onChange:function(event){if(['checkbox','radio'].includes(attrs.type))checkedEdit(event.target.checked);else if(attrs.type!=='file')valueEdit(event.target.value);}},safeData(attrs));
        var blockProps=blockEditor.useBlockProps(attrs.label?{className:attrs.labelClassName||undefined,style:styleObject(attrs.labelStyle)}:inputProps);
        var labelContent=attrs.labelMarkup?createElement(RichText,{tagName:'span',value:attrs.labelMarkup,allowedFormats:['core/bold','core/italic','core/strikethrough','core/underline'],onChange:function(labelMarkup){props.setAttributes( { labelMarkup: labelMarkup } );}}):attrs.label;
        var field=attrs.label?createElement('label',blockProps,labelContent,createElement('input',inputProps)):createElement('input',blockProps);
        var settings=[createElement(components.TextControl,{label:'Label',value:attrs.label||'',onChange:function(label){props.setAttributes( { label: label } );}}),
            createElement(components.TextControl,{label:'Field name',value:attrs.name||'',onChange:function(name){props.setAttributes({name:name});}}),
            createElement(components.TextControl,{label:'Placeholder',value:attrs.placeholder||'',onChange:function(placeholder){props.setAttributes({placeholder:placeholder});}}),
            createElement(components.SelectControl,{label:'Type',value:attrs.type||'text',options:['text','email','tel','number','search','checkbox','radio','hidden','submit','file'].map(function(type){return {label:type,value:type};}),onChange:function(type){props.setAttributes({type:type,initialValue:attrs.value||'',initialChecked:!!attrs.checked,indeterminate:false});}}),
            createElement(components.ToggleControl,{label:'Required',checked:!!attrs.required,onChange:function(required){props.setAttributes({required:required});}}),
            createElement(components.ToggleControl,{label:'Disabled',checked:!!attrs.disabled,onChange:function(disabled){props.setAttributes({disabled:disabled});}})];
        if(['checkbox','radio'].includes(attrs.type))settings.push(createElement(components.ToggleControl,{label:'Default checked',checked:!!attrs.checked,onChange:checkedEdit}));
        else if(attrs.type!=='file')settings.push(createElement(components.TextControl,{label:'Default value',value:attrs.value||'',onChange:valueEdit}));
        return createElement(element.Fragment,null,createElement(InspectorControls,null,createElement(components.PanelBody,{title:'Field settings'},...settings)),field);
    }
    function save(props){return createElement(element.RawHTML,null,markup(props.attributes));}
    blocks.registerBlockType('__BLOCK_NAME__',{attributes:attributes,supports:{html:false},edit:edit,save:save});
})(window.wp.blocks,window.wp.blockEditor,window.wp.components,window.wp.element);
