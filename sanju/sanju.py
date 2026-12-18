import ollama
response = ollama.chat(
model='llama3.2',
messages=[
{
'role': 'user',
'content': 'what is the full form of AI'
}
]
)
print("AI Response:")
print(response['message']['content'])


